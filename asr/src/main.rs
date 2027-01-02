//! Ultra-lightweight internal HTTP microservice wrapping Telegram's TinyASR + tinylid.
//! Supports ONLY Arabic (Egyptian `ar-EG` default + MSA `ar`), English (`en`), and French (`fr`).
//! Models load lazily from disk via `Models::load_file`, keep at most `ASR_MAX_LOADED_PACKS`
//! packs in RAM (LRU), and unload completely after `ASR_IDLE_UNLOAD_SECONDS` of inactivity.

#![deny(unsafe_code)]

use std::collections::HashMap;
use std::io::{BufRead, BufReader, Read, Write};
use std::net::{TcpListener, TcpStream};
use std::path::PathBuf;
use std::process::{Command, Stdio};
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::mpsc::{self, Receiver, Sender};
use std::sync::{Arc, Mutex};
use std::thread;
use std::time::{Duration, Instant};

use tinyasr::{DEFAULT_BEAM, Event, Models, Options, SAMPLE_RATE, Session, Transcription, Word};

const MAX_AUDIO_BYTES: usize = 12 * 1024 * 1024;
const MAX_JSON_BYTES: usize = 18 * 1024 * 1024;
const MAX_CHUNK_BYTES: usize = 512 * 1024; // ~16 s of s16le mono 16 kHz
const MAX_STREAM_SESSIONS: usize = 8;
const STREAM_IDLE_TIMEOUT: Duration = Duration::from_secs(90);
const AUTO_DETECT_SAMPLES: usize = (SAMPLE_RATE as usize) * 11 / 5; // 2.2 s buffered for sharper en/fr/ar LID
const MAX_AUTO_DETECT_SAMPLES: usize = (SAMPLE_RATE as usize) * 5; // cap detection wait at 5 s
const MAX_REDETECT_SAMPLES: usize = (SAMPLE_RATE as usize) * 30; // keep up to 30 s PCM for self-correcting Auto-LID
const FINAL_DUAL_CHECK_MAX_SAMPLES: usize = (SAMPLE_RATE as usize) * 16; // en vs fr tie-break on short clips
const FINAL_REFINE_MAX_SAMPLES: usize = (SAMPLE_RATE as usize) * 14; // high-beam pass cleans early streaming glitches
const LID_LOCK_CONFIDENCE: f32 = 0.82;
const LID_REDETECT_AT: [usize; 2] = [(SAMPLE_RATE as usize) * 19 / 5, (SAMPLE_RATE as usize) * 6]; // 3.8 s and 6.0 s
const LID_CANDIDATES: &[&str] = &["ar", "en", "fr"];
const LATIN_LID_CANDIDATES: &[&str] = &["en", "fr"];

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
enum PackKey {
    Ar,
    En,
    Fr,
}

impl PackKey {
    fn filename(self) -> &'static str {
        match self {
            PackKey::Ar => "ar.tzf",
            PackKey::En => "en.tzf",
            PackKey::Fr => "fr.tzf",
        }
    }

    fn as_str(self) -> &'static str {
        match self {
            PackKey::Ar => "ar",
            PackKey::En => "en",
            PackKey::Fr => "fr",
        }
    }
}

#[derive(Clone, Debug, PartialEq, Eq)]
enum RequestedLang {
    Auto,
    Fixed { pack: PackKey, code: String },
}

fn parse_lang(raw: &str, ar_default: &str) -> Result<RequestedLang, String> {
    let norm = raw.trim().to_ascii_lowercase().replace('_', "-");
    if norm.is_empty() || norm == "auto" {
        return Ok(RequestedLang::Auto);
    }
    if norm == "ar" || norm == "ar-msa" {
        return Ok(RequestedLang::Fixed {
            pack: PackKey::Ar,
            code: if norm == "ar-msa" { "ar".into() } else { ar_default.into() },
        });
    }
    if norm == "ar-eg" || norm == "arz" || norm == "egy" || norm == "egyptian" {
        return Ok(RequestedLang::Fixed {
            pack: PackKey::Ar,
            code: "ar-EG".into(),
        });
    }
    if norm.starts_with("ar-") {
        return Ok(RequestedLang::Fixed {
            pack: PackKey::Ar,
            code: ar_default.into(),
        });
    }
    if norm == "en" || norm.starts_with("en-") {
        return Ok(RequestedLang::Fixed {
            pack: PackKey::En,
            code: "en".into(),
        });
    }
    if norm == "fr" || norm.starts_with("fr-") {
        return Ok(RequestedLang::Fixed {
            pack: PackKey::Fr,
            code: "fr".into(),
        });
    }
    Err(format!(
        "Unsupported language '{raw}'. Supported: auto, ar-EG, ar, en, fr."
    ))
}

fn resolve_detected_lang(code: &str, ar_default: &str) -> (PackKey, String) {
    let lower = code.trim().to_ascii_lowercase();
    if lower.starts_with("fr") {
        (PackKey::Fr, "fr".into())
    } else if lower.starts_with("en") {
        (PackKey::En, "en".into())
    } else {
        (PackKey::Ar, ar_default.into())
    }
}

struct Config {
    models_dir: PathBuf,
    bind_addr: String,
    threads: usize,
    max_loaded_packs: usize,
    idle_unload: Duration,
    ar_default: String,
    default_beam: usize,
}

impl Config {
    fn from_env() -> Self {
        let models_dir = PathBuf::from(
            std::env::var("ASR_MODELS_DIR").unwrap_or_else(|_| "/models".into()),
        );
        let port: u16 = std::env::var("ASR_PORT")
            .ok()
            .and_then(|v| v.parse().ok())
            .unwrap_or(8102);
        let host = std::env::var("ASR_HOST").unwrap_or_else(|_| "0.0.0.0".into());
        let threads = std::env::var("ASR_THREADS")
            .ok()
            .and_then(|v| v.parse::<usize>().ok())
            .filter(|&n| n >= 1 && n <= 16)
            .unwrap_or_else(|| {
                thread::available_parallelism()
                    .map(|n| n.get().min(2))
                    .unwrap_or(2)
            });
        let max_loaded_packs = std::env::var("ASR_MAX_LOADED_PACKS")
            .ok()
            .and_then(|v| v.parse::<usize>().ok())
            .map(|n| n.clamp(1, 3))
            .unwrap_or(2);
        let idle_secs = std::env::var("ASR_IDLE_UNLOAD_SECONDS")
            .ok()
            .and_then(|v| v.parse::<u64>().ok())
            .unwrap_or(900);
        let ar_default_raw = std::env::var("ASR_ARABIC_DIALECT")
            .unwrap_or_else(|_| "ar-EG".into());
        let ar_default = if ar_default_raw.trim().eq_ignore_ascii_case("ar") {
            "ar".into()
        } else {
            "ar-EG".into()
        };
        let default_beam = std::env::var("ASR_BEAM")
            .ok()
            .and_then(|v| v.parse::<usize>().ok())
            .map(|b| b.clamp(1, 8))
            .unwrap_or(DEFAULT_BEAM);
        Self {
            models_dir,
            bind_addr: format!("{host}:{port}"),
            threads,
            max_loaded_packs,
            idle_unload: Duration::from_secs(idle_secs),
            ar_default,
            default_beam,
        }
    }
}

struct CachedPack {
    models: Arc<Models>,
    last_used: Instant,
}

struct CachedLid {
    model: Arc<tinyasr::lid::Model>,
    last_used: Instant,
}

struct ModelStore {
    cfg: Config,
    packs: Mutex<HashMap<PackKey, CachedPack>>,
    lid: Mutex<Option<CachedLid>>,
}

impl ModelStore {
    fn new(cfg: Config) -> Self {
        Self {
            cfg,
            packs: Mutex::new(HashMap::new()),
            lid: Mutex::new(None),
        }
    }

    fn loaded_pack_names(&self) -> Vec<&'static str> {
        let g = self.packs.lock().unwrap_or_else(|e| e.into_inner());
        let mut names: Vec<&'static str> = g.keys().map(|k| k.as_str()).collect();
        names.sort_unstable();
        names
    }

    fn lid_loaded(&self) -> bool {
        self.lid.lock().unwrap_or_else(|e| e.into_inner()).is_some()
    }

    fn get_pack(&self, key: PackKey) -> Result<Arc<Models>, String> {
        {
            let mut map = self.packs.lock().unwrap_or_else(|e| e.into_inner());
            if let Some(entry) = map.get_mut(&key) {
                entry.last_used = Instant::now();
                return Ok(Arc::clone(&entry.models));
            }
        }
        let asr_path = self.cfg.models_dir.join(key.filename());
        let vad_path = self.cfg.models_dir.join("silero_vad.onnx");
        let para_path = self.cfg.models_dir.join("tinypar.tpar");
        let mut models = Models::load_file(&asr_path, &vad_path)
            .map_err(|e| format!("Failed loading {}: {e}", key.filename()))?;
        if para_path.is_file() {
            if let Err(e) = models.set_para_file(Some(&para_path)) {
                eprintln!("[asr] warning: tinypar skipped: {e}");
            }
        }
        models.set_threads(self.cfg.threads);
        let arc = Arc::new(models);
        let mut map = self.packs.lock().unwrap_or_else(|e| e.into_inner());
        while map.len() >= self.cfg.max_loaded_packs {
            if let Some((&oldest_key, _)) = map.iter().min_by_key(|(_, v)| v.last_used) {
                map.remove(&oldest_key);
            } else {
                break;
            }
        }
        map.insert(
            key,
            CachedPack {
                models: Arc::clone(&arc),
                last_used: Instant::now(),
            },
        );
        eprintln!(
            "[asr] loaded pack '{}' (threads={}, cached={})",
            key.as_str(),
            self.cfg.threads,
            map.len()
        );
        Ok(arc)
    }

    fn get_lid(&self) -> Result<Arc<tinyasr::lid::Model>, String> {
        {
            let mut slot = self.lid.lock().unwrap_or_else(|e| e.into_inner());
            if let Some(cached) = slot.as_mut() {
                cached.last_used = Instant::now();
                return Ok(Arc::clone(&cached.model));
            }
        }
        let lid_bytes = std::fs::read(self.cfg.models_dir.join("tinylid.bin"))
            .map_err(|e| format!("Failed reading tinylid.bin: {e}"))?;
        let mut model = tinyasr::lid::Model::from_bytes(&lid_bytes)
            .map_err(|e| format!("Failed loading tinylid.bin: {e}"))?;
        drop(lid_bytes);
        let vad_path = self.cfg.models_dir.join("silero_vad.onnx");
        if let Ok(vad_bytes) = std::fs::read(&vad_path) {
            let _ = model.set_vad(&vad_bytes);
        }
        model.set_threads(self.cfg.threads);
        let arc = Arc::new(model);
        let mut slot = self.lid.lock().unwrap_or_else(|e| e.into_inner());
        *slot = Some(CachedLid {
            model: Arc::clone(&arc),
            last_used: Instant::now(),
        });
        eprintln!("[asr] loaded tinylid");
        Ok(arc)
    }

    fn detect_lang(&self, pcm: &[f32]) -> (PackKey, String, f32) {
        if pcm.len() < 1600 {
            return (PackKey::Ar, self.cfg.ar_default.clone(), 0.0);
        }
        let Ok(lid) = self.get_lid() else {
            return (PackKey::Ar, self.cfg.ar_default.clone(), 0.0);
        };
        let slice = if pcm.len() > MAX_REDETECT_SAMPLES {
            &pcm[..MAX_REDETECT_SAMPLES]
        } else {
            pcm
        };
        match lid.detect(slice, LID_CANDIDATES) {
            Some((code, prob)) => {
                let (pack, resolved) = resolve_detected_lang(&code, &self.cfg.ar_default);
                // When the 3-way pass picks English or French with moderate confidence, run a direct
                // binary en-vs-fr check so Arabic probability mass never blurs the en/fr boundary.
                if (pack == PackKey::En || pack == PackKey::Fr) && prob < 0.88 {
                    if let Some((bin_code, bin_prob)) = lid.detect(slice, LATIN_LID_CANDIDATES) {
                        let (bin_pack, bin_resolved) = resolve_detected_lang(&bin_code, &self.cfg.ar_default);
                        if bin_pack == PackKey::En || bin_pack == PackKey::Fr {
                            return (bin_pack, bin_resolved, bin_prob.max(prob));
                        }
                    }
                }
                (pack, resolved, prob)
            }
            None => (PackKey::Ar, self.cfg.ar_default.clone(), 0.0),
        }
    }

    fn detect_latin_pair(&self, pcm: &[f32]) -> Option<(PackKey, String, f32)> {
        if pcm.len() < 1600 {
            return None;
        }
        let lid = self.get_lid().ok()?;
        let slice = if pcm.len() > MAX_REDETECT_SAMPLES {
            &pcm[..MAX_REDETECT_SAMPLES]
        } else {
            pcm
        };
        let (code, prob) = lid.detect(slice, LATIN_LID_CANDIDATES)?;
        let (pack, resolved) = resolve_detected_lang(&code, &self.cfg.ar_default);
        Some((pack, resolved, prob))
    }

    fn pick_effective_lang(&self, models: &Models, desired: &str) -> String {
        let langs = models.langs();
        if langs.iter().any(|l| l.eq_ignore_ascii_case(desired)) {
            return desired.to_string();
        }
        let base = desired.split(['-', '_']).next().unwrap_or(desired);
        if let Some(found) = langs.iter().find(|l| l.eq_ignore_ascii_case(base)) {
            return (*found).to_string();
        }
        langs.first().copied().unwrap_or(desired).to_string()
    }

    fn reap_idle(&self) {
        if self.cfg.idle_unload.is_zero() {
            return;
        }
        let now = Instant::now();
        {
            let mut map = self.packs.lock().unwrap_or_else(|e| e.into_inner());
            let before = map.len();
            map.retain(|_, v| now.duration_since(v.last_used) < self.cfg.idle_unload);
            if map.len() < before {
                eprintln!("[asr] unloaded {} idle model pack(s)", before - map.len());
            }
        }
        {
            let mut slot = self.lid.lock().unwrap_or_else(|e| e.into_inner());
            if let Some(cached) = slot.as_ref() {
                if now.duration_since(cached.last_used) >= self.cfg.idle_unload {
                    *slot = None;
                    eprintln!("[asr] unloaded idle tinylid");
                }
            }
        }
    }
}

fn join_words(words: &[Word]) -> String {
    let mut out = String::new();
    for w in words {
        let t = w.text.as_str();
        if t.is_empty() {
            continue;
        }
        if t == "\n" || t == "\n\n" {
            while out.ends_with(' ') {
                out.pop();
            }
            out.push_str(t);
            continue;
        }
        if !out.is_empty() && !w.join && !out.ends_with('\n') {
            out.push(' ');
        }
        out.push_str(t);
    }
    out.trim().to_string()
}

enum StreamCmd {
    Chunk(Vec<f32>, Sender<StreamReply>),
    Finish(Sender<StreamReply>),
    Cancel,
}

struct StreamReply {
    committed: String,
    partial: String,
    text: String,
    language: String,
    confidence: f32,
    error: Option<String>,
}

struct StreamHandle {
    tx: Sender<StreamCmd>,
    last_active: Instant,
}

struct StreamManager {
    sessions: Mutex<HashMap<String, StreamHandle>>,
    seq: AtomicU64,
}

impl StreamManager {
    fn new() -> Self {
        Self {
            sessions: Mutex::new(HashMap::new()),
            seq: AtomicU64::new(1),
        }
    }

    fn reap_stale(&self) {
        let now = Instant::now();
        let mut map = self.sessions.lock().unwrap_or_else(|e| e.into_inner());
        let stale: Vec<String> = map
            .iter()
            .filter(|(_, h)| now.duration_since(h.last_active) >= STREAM_IDLE_TIMEOUT)
            .map(|(id, _)| id.clone())
            .collect();
        for id in stale {
            if let Some(h) = map.remove(&id) {
                let _ = h.tx.send(StreamCmd::Cancel);
            }
        }
    }

    fn start(&self, store: Arc<ModelStore>, req_lang: RequestedLang) -> Result<String, String> {
        self.reap_stale();
        let mut map = self.sessions.lock().unwrap_or_else(|e| e.into_inner());
        if map.len() >= MAX_STREAM_SESSIONS {
            return Err("Too many active voice sessions. Please try again shortly.".into());
        }
        let n = self.seq.fetch_add(1, Ordering::Relaxed);
        let ts = std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .map(|d| d.as_nanos())
            .unwrap_or(0);
        let id = format!("s{n}-{:x}", ts & 0xffff_ffff_ffff);
        let (tx, rx) = mpsc::channel();
        map.insert(
            id.clone(),
            StreamHandle {
                tx,
                last_active: Instant::now(),
            },
        );
        thread::spawn(move || run_stream_worker(store, req_lang, rx));
        Ok(id)
    }

    fn send_chunk(&self, id: &str, pcm: Vec<f32>) -> Result<StreamReply, (u16, String)> {
        let tx = {
            let mut map = self.sessions.lock().unwrap_or_else(|e| e.into_inner());
            let Some(h) = map.get_mut(id) else {
                return Err((404, "Voice session not found or expired.".into()));
            };
            h.last_active = Instant::now();
            h.tx.clone()
        };
        let (rtx, rrx) = mpsc::channel();
        tx.send(StreamCmd::Chunk(pcm, rtx))
            .map_err(|_| (404, "Voice session closed.".into()))?;
        rrx.recv_timeout(Duration::from_secs(20))
            .map_err(|_| (504, "Voice stream timed out.".into()))
    }

    fn finish(&self, id: &str) -> Result<StreamReply, (u16, String)> {
        let tx = {
            let mut map = self.sessions.lock().unwrap_or_else(|e| e.into_inner());
            let Some(h) = map.remove(id) else {
                return Err((404, "Voice session not found or expired.".into()));
            };
            h.tx
        };
        let (rtx, rrx) = mpsc::channel();
        tx.send(StreamCmd::Finish(rtx))
            .map_err(|_| (404, "Voice session closed.".into()))?;
        rrx.recv_timeout(Duration::from_secs(30))
            .map_err(|_| (504, "Voice finalization timed out.".into()))
    }

    fn cancel(&self, id: &str) {
        let removed = self.sessions.lock().unwrap_or_else(|e| e.into_inner()).remove(id);
        if let Some(h) = removed {
            let _ = h.tx.send(StreamCmd::Cancel);
        }
    }
}

fn apply_events(events: Vec<Event>, committed_words: &mut Vec<Word>, partial_words: &mut Vec<Word>) {
    for ev in events {
        match ev {
            Event::Commit(ws) => {
                committed_words.extend(ws);
                partial_words.clear();
            }
            Event::Replace(ws) => {
                *committed_words = ws;
                partial_words.clear();
            }
            Event::Partial { open, tail } => {
                partial_words.clear();
                partial_words.extend(open);
                partial_words.extend(tail);
            }
            Event::Eou { .. } => {}
        }
    }
}

fn combine_text(committed: &str, partial: &str) -> String {
    match (committed.is_empty(), partial.is_empty()) {
        (true, true) => String::new(),
        (false, true) => committed.to_string(),
        (true, false) => partial.to_string(),
        (false, false) => {
            if committed.ends_with('\n') {
                format!("{committed}{partial}")
            } else {
                format!("{committed} {partial}")
            }
        }
    }
}

/// Scores how strongly a decoded Latin-script transcript matches real English vs French vocabulary.
/// Used solely as a tie-breaker when tinylid's confidence between `en` and `fr` is ambiguous.
fn lexical_lang_score(text: &str, pack: PackKey) -> f32 {
    if text.trim().is_empty() {
        return -1.0;
    }
    let low = text.to_lowercase();
    let has_fr_accent = low
        .chars()
        .any(|c| matches!(c, 'à' | 'â' | 'ç' | 'é' | 'è' | 'ê' | 'ë' | 'î' | 'ï' | 'ô' | 'ù' | 'û' | 'ü' | 'œ'));
    let has_fr_elision = [
        "j'", "j’", "l'", "l’", "d'", "d’", "c'", "c’", "m'", "m’", "t'", "t’", "n'", "n’", "s'", "s’", "qu'", "qu’",
    ]
    .iter()
    .filter(|p| low.contains(*p))
    .count() as f32;

    const FR_WORDS: &[&str] = &[
        "bonjour", "bonsoir", "salut", "coucou", "merci", "oui", "non", "je", "tu", "il", "elle",
        "nous", "vous", "ils", "elles", "suis", "appelle", "veux", "peux", "pouvez",
        "vais", "vas", "va", "bien", "très", "tres", "comment", "pourquoi", "quand", "combien",
        "avec", "pour", "dans", "sur", "sans", "chez", "une", "un", "des", "les", "est", "sont",
        "pas", "plus", "cette", "notre", "votre", "faire", "fais", "créer", "creer", "modifier",
        "entreprise", "agent", "agents", "compétence", "compétences", "ça", "ca", "mon", "ma", "mes",
        "au", "aux", "du", "de", "la", "le", "et", "ou", "mais", "donc", "svp", "revoir", "alors",
    ];
    const EN_WORDS: &[&str] = &[
        "hello", "hi", "hey", "thanks", "thank", "yes", "no", "the", "and", "or", "but", "for",
        "with", "from", "into", "about", "this", "that", "these", "those", "what", "which", "who",
        "when", "where", "why", "how", "can", "could", "would", "should", "will", "want", "need",
        "like", "make", "create", "build", "edit", "update", "delete", "show", "list", "please",
        "you", "your", "our", "my", "me", "we", "they", "is", "are", "was", "were", "am", "be",
        "have", "has", "had", "do", "does", "did", "not", "very", "good", "name", "company", "skill",
        "skills", "trading", "support", "help", "me", "it", "its", "of", "to", "in", "on", "at",
    ];

    let mut tokens: Vec<&str> = Vec::new();
    for tok in low.split(|c: char| !c.is_alphanumeric() && c != '\'' && c != '’') {
        if !tok.is_empty() {
            tokens.push(tok);
        }
    }
    if tokens.is_empty() {
        return -1.0;
    }

    let fr_hits = tokens
        .iter()
        .filter(|t| FR_WORDS.contains(*t))
        .count() as f32
        + has_fr_elision * 1.4
        + if has_fr_accent { 1.8 } else { 0.0 };
    let en_hits = tokens
        .iter()
        .filter(|t| EN_WORDS.contains(*t))
        .count() as f32;
    let total = tokens.len() as f32;

    match pack {
        PackKey::Fr => (fr_hits - en_hits * 0.65) / total.max(1.0) + (fr_hits * 0.08),
        PackKey::En => (en_hits - fr_hits * 0.65) / total.max(1.0) + (en_hits * 0.08),
        PackKey::Ar => 0.0,
    }
}

/// Decides between English and French candidates using tinylid probability + lexical transcript fit.
fn pick_best_latin_candidate(
    first_pack: PackKey,
    first_lang: String,
    first_text: String,
    first_prob: f32,
    second_pack: PackKey,
    second_lang: String,
    second_text: String,
) -> (PackKey, String, String, f32) {
    let second_prob = (1.0 - first_prob).clamp(0.0, 1.0);
    let s1 = lexical_lang_score(&first_text, first_pack) + first_prob * 0.85;
    let s2 = lexical_lang_score(&second_text, second_pack) + second_prob * 0.85;
    if s2 > s1 + 0.12 && !second_text.trim().is_empty() {
        (second_pack, second_lang, second_text, second_prob.max(first_prob * 0.9))
    } else {
        (first_pack, first_lang, first_text, first_prob)
    }
}

fn push_recorded_pcm(recorded: &mut Vec<f32>, chunk: &[f32]) {
    if recorded.len() >= MAX_REDETECT_SAMPLES {
        return;
    }
    let remain = MAX_REDETECT_SAMPLES - recorded.len();
    let take = remain.min(chunk.len());
    recorded.extend_from_slice(&chunk[..take]);
}

enum DriveOutcome {
    Cancelled,
    Switch {
        next_pack: PackKey,
        next_lang: String,
        next_prob: f32,
        finish_after: bool,
    },
    Finished {
        text: String,
        language: String,
        confidence: f32,
    },
}

#[allow(clippy::too_many_arguments)]
fn drive_active_session(
    store: &Arc<ModelStore>,
    sess: &mut Session<'_>,
    rx: &Receiver<StreamCmd>,
    active_pack: PackKey,
    active_lang: &str,
    confidence: f32,
    auto_mode: bool,
    lid_locked: &mut bool,
    next_redetect_idx: &mut usize,
    recorded_pcm: &mut Vec<f32>,
    committed_words: &mut Vec<Word>,
    partial_words: &mut Vec<Word>,
    pending_finish_reply: &mut Option<Sender<StreamReply>>,
) -> DriveOutcome {
    loop {
        let Ok(cmd) = rx.recv_timeout(STREAM_IDLE_TIMEOUT) else {
            return DriveOutcome::Cancelled;
        };
        match cmd {
            StreamCmd::Cancel => return DriveOutcome::Cancelled,
            StreamCmd::Chunk(pcm, rtx) => {
                if !pcm.is_empty() {
                    push_recorded_pcm(recorded_pcm, &pcm);
                    let evs = sess.push(&pcm);
                    apply_events(evs, committed_words, partial_words);
                }

                // Self-correcting Auto-LID: if initial confidence was moderate/ambiguous, re-check
                // at 3.8s and 6.0s of audio and transparently replay with the stronger language pack.
                if auto_mode && !*lid_locked && *next_redetect_idx < LID_REDETECT_AT.len() {
                    let threshold = LID_REDETECT_AT[*next_redetect_idx];
                    if recorded_pcm.len() >= threshold {
                        *next_redetect_idx += 1;
                        let (cand_pack, cand_lang, cand_prob) = store.detect_lang(recorded_pcm);
                        if cand_pack != active_pack && cand_prob >= 0.56 && cand_prob > confidence + 0.06 {
                            let _ = rtx.send(StreamReply {
                                committed: String::new(),
                                partial: String::new(),
                                text: String::new(),
                                language: cand_lang.clone(),
                                confidence: cand_prob,
                                error: None,
                            });
                            return DriveOutcome::Switch {
                                next_pack: cand_pack,
                                next_lang: cand_lang,
                                next_prob: cand_prob,
                                finish_after: false,
                            };
                        }
                        if cand_pack == active_pack && cand_prob >= LID_LOCK_CONFIDENCE {
                            *lid_locked = true;
                        }
                    }
                }

                let committed = join_words(committed_words);
                let partial = join_words(partial_words);
                let text = combine_text(&committed, &partial);
                let _ = rtx.send(StreamReply {
                    committed,
                    partial,
                    text,
                    language: active_lang.to_string(),
                    confidence,
                    error: None,
                });
            }
            StreamCmd::Finish(rtx) => {
                let evs = sess.finish();
                apply_events(evs, committed_words, partial_words);
                let stream_text = join_words(committed_words);

                if auto_mode && recorded_pcm.len() >= AUTO_DETECT_SAMPLES {
                    let (final_pack, final_lang, final_prob) = store.detect_lang(recorded_pcm);
                    if final_pack != active_pack && final_prob >= 0.55 {
                        *pending_finish_reply = Some(rtx);
                        return DriveOutcome::Switch {
                            next_pack: final_pack,
                            next_lang: final_lang,
                            next_prob: final_prob,
                            finish_after: true,
                        };
                    }
                    // For short clips with uncertain confidence, also save `rtx` and refine in caller.
                    let final_conf = if final_pack == active_pack { final_prob.max(confidence) } else { confidence };
                    *pending_finish_reply = Some(rtx);
                    return DriveOutcome::Finished {
                        text: stream_text,
                        language: active_lang.to_string(),
                        confidence: final_conf,
                    };
                }

                let _ = rtx.send(StreamReply {
                    committed: stream_text.clone(),
                    partial: String::new(),
                    text: stream_text.clone(),
                    language: active_lang.to_string(),
                    confidence,
                    error: None,
                });
                return DriveOutcome::Finished {
                    text: stream_text,
                    language: active_lang.to_string(),
                    confidence,
                };
            }
        }
    }
}

fn finalize_auto_transcript(
    store: &ModelStore,
    active_pack: PackKey,
    active_lang: String,
    active_text: String,
    active_conf: f32,
    recorded_pcm: &[f32],
    refine_single_pass: bool,
) -> (String, String, f32) {
    let best_pack = active_pack;
    let mut best_lang = active_lang;
    let mut best_text = active_text;
    let mut best_conf = active_conf;

    // On short utterances with less-than-certain confidence, re-decode cleanly with default_beam
    // to eliminate low_cpu streaming artifacts (e.g. garbled first words).
    if refine_single_pass && recorded_pcm.len() <= FINAL_REFINE_MAX_SAMPLES && best_conf < 0.92 {
        if let Ok(m) = store.get_pack(best_pack) {
            let eff = store.pick_effective_lang(&m, &best_lang);
            if let Ok(refined) = transcribe_pcm(&m, &eff, recorded_pcm, store.cfg.default_beam) {
                if !refined.trim().is_empty() {
                    best_text = refined;
                    best_lang = eff;
                }
            }
        }
    }

    // When tinylid is ambiguous between English and French on a short clip, compare BOTH models
    // using real-word lexical scoring + tinylid probability prior so en/fr never get mixed up.
    if (best_pack == PackKey::En || best_pack == PackKey::Fr)
        && recorded_pcm.len() <= FINAL_DUAL_CHECK_MAX_SAMPLES
    {
        let (lid_pack, _lid_lang, lid_prob) = store
            .detect_latin_pair(recorded_pcm)
            .unwrap_or((best_pack, best_lang.clone(), best_conf));
        let cur_score = lexical_lang_score(&best_text, best_pack);
        let looks_uncertain = lid_prob < 0.84 || lid_pack != best_pack || cur_score < 0.35;
        if looks_uncertain {
            let alt_pack = if best_pack == PackKey::Fr { PackKey::En } else { PackKey::Fr };
            let alt_code = if alt_pack == PackKey::Fr { "fr" } else { "en" };
            let first_prob = if lid_pack == best_pack { lid_prob } else { 1.0 - lid_prob };
            if let Ok(alt_m) = store.get_pack(alt_pack) {
                let alt_eff = store.pick_effective_lang(&alt_m, alt_code);
                if let Ok(alt_text) = transcribe_pcm(&alt_m, &alt_eff, recorded_pcm, store.cfg.default_beam) {
                    let (_wp, wl, wt, wc) = pick_best_latin_candidate(
                        best_pack,
                        best_lang.clone(),
                        best_text.clone(),
                        first_prob,
                        alt_pack,
                        alt_eff,
                        alt_text,
                    );
                    best_lang = wl;
                    best_text = wt;
                    best_conf = wc;
                }
            }
        }
    }

    (best_text, best_lang, best_conf)
}

fn run_stream_worker(store: Arc<ModelStore>, req_lang: RequestedLang, rx: Receiver<StreamCmd>) {
    let auto_mode = matches!(req_lang, RequestedLang::Auto);
    let mut active_pack = PackKey::Ar;
    let mut active_lang = String::new();
    let mut loaded_models: Option<Arc<Models>> = None;
    let mut confidence = 1.0_f32;
    let mut recorded_pcm: Vec<f32> = Vec::new();
    let mut committed_words: Vec<Word> = Vec::new();
    let mut partial_words: Vec<Word> = Vec::new();
    let mut lid_locked = !auto_mode;
    let mut next_redetect_idx = 0usize;
    let mut switches = 0usize;

    let init_fixed = |store: &ModelStore, pack: PackKey, code: &str| -> Result<(Arc<Models>, String), String> {
        let m = store.get_pack(pack)?;
        let effective = store.pick_effective_lang(&m, code);
        Ok((m, effective))
    };

    if let RequestedLang::Fixed { pack, code } = &req_lang {
        match init_fixed(&store, *pack, code) {
            Ok((m, eff)) => {
                active_pack = *pack;
                loaded_models = Some(m);
                active_lang = eff;
            }
            Err(e) => {
                while let Ok(cmd) = rx.recv_timeout(STREAM_IDLE_TIMEOUT) {
                    match cmd {
                        StreamCmd::Chunk(_, rtx) => {
                            let _ = rtx.send(StreamReply {
                                committed: String::new(),
                                partial: String::new(),
                                text: String::new(),
                                language: String::new(),
                                confidence: 0.0,
                                error: Some(e.clone()),
                            });
                        }
                        StreamCmd::Finish(rtx) => {
                            let _ = rtx.send(StreamReply {
                                committed: String::new(),
                                partial: String::new(),
                                text: String::new(),
                                language: String::new(),
                                confidence: 0.0,
                                error: Some(e.clone()),
                            });
                            return;
                        }
                        StreamCmd::Cancel => return,
                    }
                }
                return;
            }
        }
    }

    let mut initial_rtx: Option<Sender<StreamReply>> = None;
    let mut replay_initial_pcm = false;
    // In Auto mode, buffer ~2.2s of active speech (max 5s) before choosing initial language pack.
    if loaded_models.is_none() {
        loop {
            let Ok(cmd) = rx.recv_timeout(STREAM_IDLE_TIMEOUT) else {
                return;
            };
            match cmd {
                StreamCmd::Cancel => return,
                StreamCmd::Chunk(pcm, rtx) => {
                    push_recorded_pcm(&mut recorded_pcm, &pcm);
                    let speech_energy = recorded_pcm.iter().map(|s| s * s).sum::<f32>()
                        / (recorded_pcm.len().max(1) as f32);
                    let enough = (recorded_pcm.len() >= AUTO_DETECT_SAMPLES && speech_energy > 0.0002)
                        || recorded_pcm.len() >= MAX_AUTO_DETECT_SAMPLES;
                    if !enough {
                        let _ = rtx.send(StreamReply {
                            committed: String::new(),
                            partial: String::new(),
                            text: String::new(),
                            language: "detecting".into(),
                            confidence: 0.0,
                            error: None,
                        });
                        continue;
                    }
                    let (pack, resolved, prob) = store.detect_lang(&recorded_pcm);
                    active_pack = pack;
                    confidence = prob;
                    lid_locked = (pack == PackKey::Ar && prob >= LID_LOCK_CONFIDENCE)
                        || prob >= 0.90;
                    match init_fixed(&store, pack, &resolved) {
                        Ok((m, eff)) => {
                            active_lang = eff;
                            loaded_models = Some(m);
                            initial_rtx = Some(rtx);
                            replay_initial_pcm = true;
                            break;
                        }
                        Err(e) => {
                            let _ = rtx.send(StreamReply {
                                committed: String::new(),
                                partial: String::new(),
                                text: String::new(),
                                language: String::new(),
                                confidence: 0.0,
                                error: Some(e),
                            });
                            return;
                        }
                    }
                }
                StreamCmd::Finish(rtx) => {
                    if recorded_pcm.is_empty() {
                        let _ = rtx.send(StreamReply {
                            committed: String::new(),
                            partial: String::new(),
                            text: String::new(),
                            language: String::new(),
                            confidence: 0.0,
                            error: None,
                        });
                        return;
                    }
                    let (pack, resolved, prob) = store.detect_lang(&recorded_pcm);
                    match init_fixed(&store, pack, &resolved) {
                        Ok((m, eff)) => {
                            let base_text = transcribe_pcm(&m, &eff, &recorded_pcm, store.cfg.default_beam)
                                .unwrap_or_default();
                            let (text, final_lang, final_conf) = finalize_auto_transcript(
                                &store, pack, eff, base_text, prob, &recorded_pcm, false,
                            );
                            let _ = rtx.send(StreamReply {
                                committed: text.clone(),
                                partial: String::new(),
                                text,
                                language: final_lang,
                                confidence: final_conf,
                                error: None,
                            });
                        }
                        Err(e) => {
                            let _ = rtx.send(StreamReply {
                                committed: String::new(),
                                partial: String::new(),
                                text: String::new(),
                                language: String::new(),
                                confidence: 0.0,
                                error: Some(e),
                            });
                        }
                    }
                    return;
                }
            }
        }
    }

    // Drive session once per language pack; replay full PCM ONLY on initial detection or a language switch.
    loop {
        let Some(m_arc) = loaded_models.as_ref().map(Arc::clone) else {
            return;
        };
        let opt = Options { beam: 2, low_cpu: true, ..Options::default() };
        let mut sess = match Session::new(&m_arc, &active_lang, opt) {
            Ok(s) => s,
            Err(e) => {
                if let Some(rtx) = initial_rtx.take() {
                    let _ = rtx.send(StreamReply {
                        committed: String::new(),
                        partial: String::new(),
                        text: String::new(),
                        language: active_lang,
                        confidence: 0.0,
                        error: Some(e),
                    });
                    return;
                }
                if let Ok(cmd) = rx.recv_timeout(STREAM_IDLE_TIMEOUT) {
                    match cmd {
                        StreamCmd::Chunk(_, rtx) | StreamCmd::Finish(rtx) => {
                            let _ = rtx.send(StreamReply {
                                committed: String::new(),
                                partial: String::new(),
                                text: String::new(),
                                language: active_lang,
                                confidence: 0.0,
                                error: Some(e),
                            });
                        }
                        StreamCmd::Cancel => {}
                    }
                }
                return;
            }
        };
        if replay_initial_pcm {
            committed_words.clear();
            partial_words.clear();
            let evs = sess.push(&recorded_pcm);
            apply_events(evs, &mut committed_words, &mut partial_words);
            replay_initial_pcm = false;
        }
        if let Some(rtx) = initial_rtx.take() {
            let committed = join_words(&committed_words);
            let partial = join_words(&partial_words);
            let text = combine_text(&committed, &partial);
            let _ = rtx.send(StreamReply {
                committed,
                partial,
                text,
                language: active_lang.clone(),
                confidence,
                error: None,
            });
        }
        let mut pending_finish_reply: Option<Sender<StreamReply>> = None;
        let outcome = drive_active_session(
            &store,
            &mut sess,
            &rx,
            active_pack,
            &active_lang,
            confidence,
            auto_mode,
            &mut lid_locked,
            &mut next_redetect_idx,
            &mut recorded_pcm,
            &mut committed_words,
            &mut partial_words,
            &mut pending_finish_reply,
        );
        drop(sess);

        match outcome {
            DriveOutcome::Cancelled => return,
            DriveOutcome::Finished { text, language, confidence: fconf } => {
                if let Some(rtx) = pending_finish_reply {
                    let (final_text, final_lang, final_conf) = finalize_auto_transcript(
                        &store, active_pack, language, text, fconf, &recorded_pcm, true,
                    );
                    let _ = rtx.send(StreamReply {
                        committed: final_text.clone(),
                        partial: String::new(),
                        text: final_text,
                        language: final_lang,
                        confidence: final_conf,
                        error: None,
                    });
                }
                return;
            }
            DriveOutcome::Switch { next_pack, next_lang, next_prob, finish_after } => {
                switches += 1;
                if finish_after {
                    if let Some(rtx) = pending_finish_reply {
                        match init_fixed(&store, next_pack, &next_lang) {
                            Ok((nm, neff)) => {
                                let base_text = transcribe_pcm(&nm, &neff, &recorded_pcm, store.cfg.default_beam)
                                    .unwrap_or_default();
                                let (ft, fl, fc) = finalize_auto_transcript(
                                    &store, next_pack, neff, base_text, next_prob, &recorded_pcm, false,
                                );
                                let _ = rtx.send(StreamReply {
                                    committed: ft.clone(),
                                    partial: String::new(),
                                    text: ft,
                                    language: fl,
                                    confidence: fc,
                                    error: None,
                                });
                            }
                            Err(_) => {
                                let text = join_words(&committed_words);
                                let _ = rtx.send(StreamReply {
                                    committed: text.clone(),
                                    partial: String::new(),
                                    text,
                                    language: active_lang,
                                    confidence,
                                    error: None,
                                });
                            }
                        }
                    }
                    return;
                }
                if switches > 2 {
                    lid_locked = true;
                    continue;
                }
                if let Ok((nm, neff)) = init_fixed(&store, next_pack, &next_lang) {
                    active_pack = next_pack;
                    active_lang = neff;
                    loaded_models = Some(nm);
                    confidence = next_prob;
                    replay_initial_pcm = true;
                } else {
                    lid_locked = true;
                }
            }
        }
    }
}

fn transcribe_pcm(models: &Models, lang: &str, pcm: &[f32], beam: usize) -> Result<String, String> {
    let mut tx = Transcription::new(models, lang, beam)?;
    let mut words: Vec<Word> = Vec::new();
    for chunk in pcm.chunks(SAMPLE_RATE as usize * 4) {
        tx.push(chunk);
        for piece in tx.by_ref() {
            words.extend(piece);
        }
    }
    tx.finish();
    for piece in tx {
        words.extend(piece);
    }
    Ok(join_words(&words))
}

fn decode_s16le_to_f32(bytes: &[u8]) -> Vec<f32> {
    let n = bytes.len() / 2;
    let mut out = Vec::with_capacity(n);
    for pair in bytes.chunks_exact(2) {
        let s = i16::from_le_bytes([pair[0], pair[1]]);
        out.push((s as f32) / 32768.0);
    }
    out
}

fn decode_f32le(bytes: &[u8]) -> Vec<f32> {
    let n = bytes.len() / 4;
    let mut out = Vec::with_capacity(n);
    for quad in bytes.chunks_exact(4) {
        let v = f32::from_le_bytes([quad[0], quad[1], quad[2], quad[3]]);
        out.push(if v.is_finite() { v.clamp(-1.0, 1.0) } else { 0.0 });
    }
    out
}

fn decode_audio_with_ffmpeg(bytes: &[u8]) -> Result<Vec<f32>, String> {
    let mut child = Command::new("ffmpeg")
        .args([
            "-hide_banner",
            "-loglevel",
            "error",
            "-nostdin",
            "-i",
            "pipe:0",
            "-f",
            "s16le",
            "-acodec",
            "pcm_s16le",
            "-ac",
            "1",
            "-ar",
            "16000",
            "pipe:1",
        ])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .map_err(|e| format!("Failed spawning ffmpeg: {e}"))?;

    let mut stdin = child.stdin.take().ok_or("ffmpeg stdin unavailable")?;
    let input = bytes.to_vec();
    let writer = thread::spawn(move || {
        let _ = stdin.write_all(&input);
    });

    let mut pcm_bytes = Vec::new();
    if let Some(stdout) = child.stdout.take() {
        // Bound decoded audio to 300 s * 16 kHz * 2 bytes = ~9.6 MB to protect RAM.
        stdout
            .take(12 * 1024 * 1024)
            .read_to_end(&mut pcm_bytes)
            .map_err(|e| format!("Failed reading ffmpeg output: {e}"))?;
    }
    let mut err_buf = Vec::new();
    if let Some(stderr) = child.stderr.take() {
        let _ = stderr.take(4096).read_to_end(&mut err_buf);
    }
    let _ = writer.join();
    let status = child
        .wait()
        .map_err(|e| format!("ffmpeg wait failed: {e}"))?;
    if !status.success() && pcm_bytes.is_empty() {
        let msg = String::from_utf8_lossy(&err_buf);
        return Err(format!("Unsupported or unreadable audio ({msg})"));
    }
    Ok(decode_s16le_to_f32(&pcm_bytes))
}

fn json_escape(s: &str) -> String {
    let mut out = String::with_capacity(s.len() + 2);
    out.push('"');
    for ch in s.chars() {
        match ch {
            '"' => out.push_str("\\\""),
            '\\' => out.push_str("\\\\"),
            '\n' => out.push_str("\\n"),
            '\r' => out.push_str("\\r"),
            '\t' => out.push_str("\\t"),
            c if (c as u32) < 0x20 => {
                out.push_str(&format!("\\u{:04x}", c as u32));
            }
            c => out.push(c),
        }
    }
    out.push('"');
    out
}

fn extract_json_string(body: &str, key: &str) -> Option<String> {
    let needle = format!("\"{key}\"");
    let mut rest = body;
    while let Some(pos) = rest.find(&needle) {
        let after = rest[pos + needle.len()..].trim_start();
        if let Some(val_start) = after.strip_prefix(':') {
            let trimmed = val_start.trim_start();
            if let Some(s) = trimmed.strip_prefix('"') {
                let mut out = String::new();
                let mut chars = s.chars();
                while let Some(ch) = chars.next() {
                    if ch == '"' {
                        return Some(out);
                    }
                    if ch == '\\' {
                        match chars.next()? {
                            '"' => out.push('"'),
                            '\\' => out.push('\\'),
                            '/' => out.push('/'),
                            'n' => out.push('\n'),
                            'r' => out.push('\r'),
                            't' => out.push('\t'),
                            'b' => out.push('\u{0008}'),
                            'f' => out.push('\u{000c}'),
                            'u' => {
                                let hex: String = chars.by_ref().take(4).collect();
                                if hex.len() == 4 {
                                    if let Ok(code) = u32::from_str_radix(&hex, 16) {
                                        if let Some(c) = char::from_u32(code) {
                                            out.push(c);
                                        }
                                    }
                                }
                            }
                            other => out.push(other),
                        }
                    } else {
                        out.push(ch);
                    }
                }
                return None;
            }
            return None;
        }
        rest = &rest[pos + needle.len()..];
    }
    None
}

fn b64_val(b: u8) -> Option<u8> {
    match b {
        b'A'..=b'Z' => Some(b - b'A'),
        b'a'..=b'z' => Some(b - b'a' + 26),
        b'0'..=b'9' => Some(b - b'0' + 52),
        b'+' | b'-' => Some(62),
        b'/' | b'_' => Some(63),
        _ => None,
    }
}

fn decode_base64(input: &str) -> Result<Vec<u8>, String> {
    let mut out = Vec::with_capacity(input.len() * 3 / 4);
    let mut buf = [0u8; 4];
    let mut len = 0usize;
    let mut pad = 0usize;
    for &b in input.as_bytes() {
        if b.is_ascii_whitespace() {
            continue;
        }
        if b == b'=' {
            buf[len] = 0;
            len += 1;
            pad += 1;
        } else if let Some(v) = b64_val(b) {
            if pad > 0 {
                return Err("Invalid base64 padding.".into());
            }
            buf[len] = v;
            len += 1;
        } else {
            return Err("Invalid base64 character.".into());
        }
        if len == 4 {
            out.push((buf[0] << 2) | (buf[1] >> 4));
            if pad < 2 {
                out.push((buf[1] << 4) | (buf[2] >> 2));
            }
            if pad < 1 {
                out.push((buf[2] << 6) | buf[3]);
            }
            if out.len() > MAX_AUDIO_BYTES {
                return Err("Audio recording exceeds 12 MB limit.".into());
            }
            len = 0;
            pad = 0;
        }
    }
    if len != 0 {
        return Err("Truncated base64 input.".into());
    }
    Ok(out)
}

fn parse_query(query: &str) -> HashMap<String, String> {
    let mut out = HashMap::new();
    for pair in query.split('&') {
        if pair.is_empty() {
            continue;
        }
        let (k, v) = pair.split_once('=').unwrap_or((pair, ""));
        out.insert(percent_decode(k), percent_decode(v));
    }
    out
}

fn percent_decode(s: &str) -> String {
    let bytes = s.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'%' && i + 2 < bytes.len() {
            if let (Some(h), Some(l)) = (hex_val(bytes[i + 1]), hex_val(bytes[i + 2])) {
                out.push((h << 4) | l);
                i += 3;
                continue;
            }
        }
        out.push(if bytes[i] == b'+' { b' ' } else { bytes[i] });
        i += 1;
    }
    String::from_utf8_lossy(&out).into_owned()
}

fn hex_val(b: u8) -> Option<u8> {
    match b {
        b'0'..=b'9' => Some(b - b'0'),
        b'a'..=b'f' => Some(b - b'a' + 10),
        b'A'..=b'F' => Some(b - b'A' + 10),
        _ => None,
    }
}

fn write_json(stream: &mut TcpStream, status: u16, body: &str) {
    let reason = match status {
        200 => "OK",
        400 => "Bad Request",
        404 => "Not Found",
        405 => "Method Not Allowed",
        413 => "Payload Too Large",
        422 => "Unprocessable Entity",
        429 => "Too Many Requests",
        500 => "Internal Server Error",
        504 => "Gateway Timeout",
        _ => "Error",
    };
    let resp = format!(
        "HTTP/1.1 {status} {reason}\r\nContent-Type: application/json; charset=utf-8\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
        body.len()
    );
    let _ = stream.write_all(resp.as_bytes());
    let _ = stream.flush();
}

fn write_err(stream: &mut TcpStream, status: u16, msg: &str) {
    write_json(stream, status, &format!("{{\"detail\":{}}}", json_escape(msg)));
}

fn read_http_request(stream: &mut TcpStream) -> Result<(String, String, String, HashMap<String, String>, Vec<u8>), (u16, String)> {
    stream.set_read_timeout(Some(Duration::from_secs(30))).ok();
    stream.set_write_timeout(Some(Duration::from_secs(30))).ok();
    let mut reader = BufReader::new(stream.try_clone().map_err(|_| (500, "Clone failed".into()))?);
    let mut req_line = String::new();
    let n = reader.read_line(&mut req_line).map_err(|_| (400, "Read failed".into()))?;
    if n == 0 {
        return Err((400, "Empty request".into()));
    }
    let mut parts = req_line.split_whitespace();
    let method = parts.next().unwrap_or("").to_string();
    let target = parts.next().unwrap_or("/");
    let (path, query) = target.split_once('?').unwrap_or((target, ""));

    let mut headers = HashMap::new();
    let mut header_count = 0usize;
    loop {
        let mut line = String::new();
        let len = reader.read_line(&mut line).map_err(|_| (400, "Bad header".into()))?;
        if len == 0 || line == "\r\n" || line == "\n" {
            break;
        }
        header_count += 1;
        if header_count > 128 {
            return Err((400, "Too many headers".into()));
        }
        if let Some((k, v)) = line.split_once(':') {
            headers.insert(k.trim().to_ascii_lowercase(), v.trim().to_string());
        }
    }

    let content_len: usize = headers
        .get("content-length")
        .and_then(|v| v.parse().ok())
        .unwrap_or(0);
    if content_len > MAX_JSON_BYTES {
        return Err((413, "Request body exceeds limit.".into()));
    }
    let mut body = vec![0u8; content_len];
    if content_len > 0 {
        reader.read_exact(&mut body).map_err(|_| (400, "Incomplete body".into()))?;
    }
    Ok((method, path.to_string(), query.to_string(), headers, body))
}

fn handle_client(mut stream: TcpStream, store: Arc<ModelStore>, streams: Arc<StreamManager>) {
    let (method, path, query_str, headers, body) = match read_http_request(&mut stream) {
        Ok(req) => req,
        Err((code, msg)) => {
            write_err(&mut stream, code, &msg);
            return;
        }
    };
    let query = parse_query(&query_str);
    let ct = headers
        .get("content-type")
        .map(|s| s.to_ascii_lowercase())
        .unwrap_or_default();

    if method == "GET" && path == "/health" {
        let loaded = store
            .loaded_pack_names()
            .into_iter()
            .map(json_escape)
            .collect::<Vec<_>>()
            .join(",");
        let body = format!(
            "{{\"ok\":true,\"provider\":\"tinyasr\",\"model\":\"tinyasr-int4\",\"languages\":[\"ar-EG\",\"ar\",\"en\",\"fr\"],\"loaded\":[{loaded}],\"lid_loaded\":{}}}",
            store.lid_loaded()
        );
        write_json(&mut stream, 200, &body);
        return;
    }

    if method != "POST" {
        write_err(&mut stream, 405, "Method not allowed.");
        return;
    }

    match path.as_str() {
        "/transcribe" => {
            let t0 = Instant::now();
            let (raw_lang, pcm, beam) = if ct.contains("application/json") {
                let Ok(text) = std::str::from_utf8(&body) else {
                    write_err(&mut stream, 400, "Invalid UTF-8 JSON.");
                    return;
                };
                let b64 = extract_json_string(text, "audio_base64").unwrap_or_default();
                if b64.is_empty() {
                    write_err(&mut stream, 422, "Audio recording is empty.");
                    return;
                }
                let audio_bytes = match decode_base64(&b64) {
                    Ok(b) => b,
                    Err(e) => {
                        write_err(&mut stream, 422, &e);
                        return;
                    }
                };
                let mime = extract_json_string(text, "mime_type")
                    .unwrap_or_else(|| "audio/ogg".into())
                    .to_ascii_lowercase();
                let lang = extract_json_string(text, "language")
                    .or_else(|| query.get("language").cloned())
                    .or_else(|| query.get("lang").cloned())
                    .unwrap_or_else(|| "auto".into());
                let pcm = if mime.contains("pcm-s16le") {
                    decode_s16le_to_f32(&audio_bytes)
                } else if mime.contains("pcm-f32le") {
                    decode_f32le(&audio_bytes)
                } else {
                    match decode_audio_with_ffmpeg(&audio_bytes) {
                        Ok(p) => p,
                        Err(e) => {
                            write_err(&mut stream, 422, &e);
                            return;
                        }
                    }
                };
                (lang, pcm, store.cfg.default_beam)
            } else {
                if body.is_empty() {
                    write_err(&mut stream, 422, "Audio recording is empty.");
                    return;
                }
                if body.len() > MAX_AUDIO_BYTES {
                    write_err(&mut stream, 413, "Audio recording exceeds 12 MB limit.");
                    return;
                }
                let lang = query
                    .get("language")
                    .or_else(|| query.get("lang"))
                    .cloned()
                    .unwrap_or_else(|| "auto".into());
                let beam = query
                    .get("beam")
                    .and_then(|v| v.parse::<usize>().ok())
                    .map(|b| b.clamp(1, 8))
                    .unwrap_or(store.cfg.default_beam);
                let pcm = if ct.contains("pcm-s16le") || query.get("format").map(String::as_str) == Some("s16le") {
                    decode_s16le_to_f32(&body)
                } else if ct.contains("pcm-f32le") || query.get("format").map(String::as_str) == Some("f32le") {
                    decode_f32le(&body)
                } else {
                    match decode_audio_with_ffmpeg(&body) {
                        Ok(p) => p,
                        Err(e) => {
                            write_err(&mut stream, 422, &e);
                            return;
                        }
                    }
                };
                (lang, pcm, beam)
            };

            let req_lang = match parse_lang(&raw_lang, &store.cfg.ar_default) {
                Ok(l) => l,
                Err(e) => {
                    write_err(&mut stream, 422, &e);
                    return;
                }
            };
            if pcm.is_empty() {
                write_json(
                    &mut stream,
                    200,
                    "{\"text\":\"\",\"language\":\"\",\"confidence\":0,\"duration_s\":0,\"elapsed_ms\":0,\"provider\":\"tinyasr\",\"model\":\"tinyasr-int4\"}",
                );
                return;
            }
            let duration_s = (pcm.len() as f32) / (SAMPLE_RATE as f32);
            let is_auto = matches!(req_lang, RequestedLang::Auto);
            let (pack, chosen_lang, confidence) = match req_lang {
                RequestedLang::Auto => store.detect_lang(&pcm),
                RequestedLang::Fixed { pack, code } => (pack, code, 1.0),
            };
            let models = match store.get_pack(pack) {
                Ok(m) => m,
                Err(e) => {
                    write_err(&mut stream, 500, &e);
                    return;
                }
            };
            let effective_lang = store.pick_effective_lang(&models, &chosen_lang);
            let raw_text = match transcribe_pcm(&models, &effective_lang, &pcm, beam) {
                Ok(t) => t,
                Err(e) => {
                    write_err(&mut stream, 500, &e);
                    return;
                }
            };
            let (text, effective_lang, confidence) = if is_auto {
                finalize_auto_transcript(&store, pack, effective_lang, raw_text, confidence, &pcm, false)
            } else {
                (raw_text, effective_lang, confidence)
            };
            let elapsed_ms = t0.elapsed().as_millis();
            let resp = format!(
                "{{\"text\":{},\"language\":{},\"confidence\":{confidence:.3},\"duration_s\":{duration_s:.2},\"elapsed_ms\":{elapsed_ms},\"provider\":\"tinyasr\",\"model\":\"tinyasr-int4\"}}",
                json_escape(&text),
                json_escape(&effective_lang)
            );
            write_json(&mut stream, 200, &resp);
        }

        "/stream/start" => {
            let raw_lang = if ct.contains("application/json") {
                std::str::from_utf8(&body)
                    .ok()
                    .and_then(|s| extract_json_string(s, "language"))
                    .unwrap_or_else(|| "auto".into())
            } else {
                query
                    .get("language")
                    .or_else(|| query.get("lang"))
                    .cloned()
                    .unwrap_or_else(|| "auto".into())
            };
            let req_lang = match parse_lang(&raw_lang, &store.cfg.ar_default) {
                Ok(l) => l,
                Err(e) => {
                    write_err(&mut stream, 422, &e);
                    return;
                }
            };
            match streams.start(store, req_lang) {
                Ok(id) => {
                    write_json(
                        &mut stream,
                        200,
                        &format!("{{\"session_id\":{},\"provider\":\"tinyasr\"}}", json_escape(&id)),
                    );
                }
                Err(e) => write_err(&mut stream, 429, &e),
            }
        }

        "/stream/chunk" => {
            let Some(sid) = query.get("session_id").filter(|s| !s.is_empty()) else {
                write_err(&mut stream, 422, "session_id is required.");
                return;
            };
            if body.len() > MAX_CHUNK_BYTES {
                write_err(&mut stream, 413, "Audio chunk too large.");
                return;
            }
            let pcm = if query.get("format").map(String::as_str) == Some("f32le") {
                decode_f32le(&body)
            } else {
                decode_s16le_to_f32(&body)
            };
            match streams.send_chunk(sid, pcm) {
                Ok(r) => {
                    if let Some(e) = r.error {
                        write_err(&mut stream, 500, &e);
                        return;
                    }
                    let resp = format!(
                        "{{\"committed\":{},\"partial\":{},\"text\":{},\"language\":{},\"confidence\":{:.3}}}",
                        json_escape(&r.committed),
                        json_escape(&r.partial),
                        json_escape(&r.text),
                        json_escape(&r.language),
                        r.confidence
                    );
                    write_json(&mut stream, 200, &resp);
                }
                Err((code, msg)) => write_err(&mut stream, code, &msg),
            }
        }

        "/stream/finish" => {
            let Some(sid) = query.get("session_id").filter(|s| !s.is_empty()) else {
                write_err(&mut stream, 422, "session_id is required.");
                return;
            };
            match streams.finish(sid) {
                Ok(r) => {
                    if let Some(e) = r.error {
                        write_err(&mut stream, 500, &e);
                        return;
                    }
                    let resp = format!(
                        "{{\"text\":{},\"language\":{},\"confidence\":{:.3},\"provider\":\"tinyasr\",\"model\":\"tinyasr-int4\"}}",
                        json_escape(&r.text),
                        json_escape(&r.language),
                        r.confidence
                    );
                    write_json(&mut stream, 200, &resp);
                }
                Err((code, msg)) => write_err(&mut stream, code, &msg),
            }
        }

        "/stream/cancel" => {
            if let Some(sid) = query.get("session_id") {
                streams.cancel(sid);
            }
            write_json(&mut stream, 200, "{\"ok\":true}");
        }

        _ => write_err(&mut stream, 404, "Not found."),
    }
}

fn main() {
    let cfg = Config::from_env();
    let bind_addr = cfg.bind_addr.clone();
    let store = Arc::new(ModelStore::new(cfg));
    let streams = Arc::new(StreamManager::new());

    let reaper_store = Arc::clone(&store);
    let reaper_streams = Arc::clone(&streams);
    thread::spawn(move || loop {
        thread::sleep(Duration::from_secs(30));
        reaper_streams.reap_stale();
        reaper_store.reap_idle();
    });

    let listener = TcpListener::bind(&bind_addr)
        .unwrap_or_else(|e| panic!("failed to bind {bind_addr}: {e}"));
    eprintln!(
        "[asr] TinyASR listening on {bind_addr} (models={:?}, langs=ar-EG/ar/en/fr, threads={}, max_packs={}, idle_unload={}s)",
        store.cfg.models_dir,
        store.cfg.threads,
        store.cfg.max_loaded_packs,
        store.cfg.idle_unload.as_secs()
    );

    for incoming in listener.incoming() {
        match incoming {
            Ok(sock) => {
                let s = Arc::clone(&store);
                let sm = Arc::clone(&streams);
                thread::spawn(move || handle_client(sock, s, sm));
            }
            Err(e) => eprintln!("[asr] accept error: {e}"),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_supported_languages_and_rejects_others() {
        assert_eq!(parse_lang("", "ar-EG").unwrap(), RequestedLang::Auto);
        assert_eq!(parse_lang("auto", "ar-EG").unwrap(), RequestedLang::Auto);
        assert_eq!(
            parse_lang("ar", "ar-EG").unwrap(),
            RequestedLang::Fixed { pack: PackKey::Ar, code: "ar-EG".into() }
        );
        assert_eq!(
            parse_lang("ar-msa", "ar-EG").unwrap(),
            RequestedLang::Fixed { pack: PackKey::Ar, code: "ar".into() }
        );
        assert_eq!(
            parse_lang("ar-EG", "ar").unwrap(),
            RequestedLang::Fixed { pack: PackKey::Ar, code: "ar-EG".into() }
        );
        assert_eq!(
            parse_lang("en-US", "ar-EG").unwrap(),
            RequestedLang::Fixed { pack: PackKey::En, code: "en".into() }
        );
        assert_eq!(
            parse_lang("fr_FR", "ar-EG").unwrap(),
            RequestedLang::Fixed { pack: PackKey::Fr, code: "fr".into() }
        );
        assert!(parse_lang("de", "ar-EG").is_err());
        assert!(parse_lang("ja", "ar-EG").is_err());
    }

    #[test]
    fn joins_words_and_paragraphs_cleanly() {
        let ws = vec![
            Word { text: "أهلاً".into(), start: 0.0, end: 0.3, join: false },
            Word { text: "بيك".into(), start: 0.3, end: 0.6, join: false },
            Word { text: "\n\n".into(), start: 0.6, end: 0.6, join: true },
            Word { text: "Hello".into(), start: 0.7, end: 1.0, join: false },
            Word { text: "!".into(), start: 1.0, end: 1.1, join: true },
        ];
        assert_eq!(join_words(&ws), "أهلاً بيك\n\nHello!");
    }

    #[test]
    fn decodes_base64_and_json_strings() {
        let decoded = decode_base64("SGVsbG8gd29ybGQ=").unwrap();
        assert_eq!(decoded, b"Hello world");
        assert!(decode_base64("bad!").is_err());
        let json = r#"{"mime_type":"audio/ogg","language":"ar-EG","note":"hi \"there\""}"#;
        assert_eq!(extract_json_string(json, "mime_type").as_deref(), Some("audio/ogg"));
        assert_eq!(extract_json_string(json, "language").as_deref(), Some("ar-EG"));
        assert_eq!(extract_json_string(json, "note").as_deref(), Some("hi \"there\""));
    }

    #[test]
    fn decodes_pcm_and_query_params() {
        let s16 = [0i16, 16384, -32768]
            .iter()
            .flat_map(|v| v.to_le_bytes())
            .collect::<Vec<u8>>();
        let f32s = decode_s16le_to_f32(&s16);
        assert_eq!(f32s.len(), 3);
        assert!((f32s[0] - 0.0).abs() < 1e-4);
        assert!((f32s[1] - 0.5).abs() < 1e-4);
        assert!((f32s[2] + 1.0).abs() < 1e-4);

        let q = parse_query("session_id=s1-abc&lang=ar%2DEG");
        assert_eq!(q.get("session_id").map(String::as_str), Some("s1-abc"));
        assert_eq!(q.get("lang").map(String::as_str), Some("ar-EG"));
    }

    #[test]
    fn lexical_scoring_separates_english_and_french_cleanly() {
        let fr_text = "Bonjour, ça va bien ? Je m'appelle Brahim.";
        assert!(lexical_lang_score(fr_text, PackKey::Fr) > lexical_lang_score(fr_text, PackKey::En));
        let en_text = "Hello, I want to create a new trading agent for my company.";
        assert!(lexical_lang_score(en_text, PackKey::En) > lexical_lang_score(en_text, PackKey::Fr));
        let (wp, wl, wt, _) = pick_best_latin_candidate(
            PackKey::En,
            "en".into(),
            "Bunjur Savabia Jimmabil".into(),
            0.55,
            PackKey::Fr,
            "fr".into(),
            "Bonjour ça va bien je m'appelle Brahim".into(),
        );
        assert_eq!(wp, PackKey::Fr);
        assert_eq!(wl, "fr");
        assert!(wt.starts_with("Bonjour"));
    }
}
