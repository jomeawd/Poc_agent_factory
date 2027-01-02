//! Ultra-lightweight internal HTTP microservice wrapping Telegram's TinyASR + Silero VAD + tinylid.
//! Supports Arabic (Egyptian `ar-EG` default + MSA `ar`), English (`en`), and French (`fr`),
//! including simultaneous intra-sentence & inter-clause code-switching across all 3 languages.
//! Keeps all 3 packs hot in RAM during active use (`ASR_MAX_LOADED_PACKS=3`) and unloads after
//! `ASR_IDLE_UNLOAD_SECONDS` of inactivity.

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

use tinyasr::{DEFAULT_BEAM, Event, Models, Options, SAMPLE_RATE, Session, Transcription, Vad, VadState, Word};

const MAX_AUDIO_BYTES: usize = 12 * 1024 * 1024;
const MAX_JSON_BYTES: usize = 18 * 1024 * 1024;
const MAX_CHUNK_BYTES: usize = 512 * 1024; // ~16 s of s16le mono 16 kHz
const MAX_STREAM_SESSIONS: usize = 8;
const STREAM_IDLE_TIMEOUT: Duration = Duration::from_secs(90);

const SR: usize = SAMPLE_RATE as usize;
const VAD_CHUNK: usize = 512; // 32 ms @ 16 kHz (Silero VAD frame)
const VAD_ON_PROB: f32 = 0.50;
const VAD_OFF_PROB: f32 = 0.35;

// Fast live startup thresholds: emit live text within ~0.9-1.4 s of speaking rather than 2.2-5 s.
const INITIAL_LID_VOICED_SAMPLES: usize = (SR * 9) / 10; // 0.90 s of active speech
const MAX_INITIAL_WAIT_SAMPLES: usize = (SR * 18) / 10; // 1.80 s hard wall cap if speech is soft/choppy

// Clause segmentation & long-monologue micro-pause boundaries.
const CLAUSE_PAUSE_FRAMES: usize = 9; // 9 * 32 ms = 288 ms silence closes phrase cleanly
const MIN_CLAUSE_SPEECH_FRAMES: usize = 12; // 12 * 32 ms = 384 ms speech required before pause split
const LONG_PAUSE_CLOSE_MS: u32 = 950; // silence >= 0.95 s keeps sentence-ending punctuation
const MAX_CLAUSE_SAMPLES: usize = (SR * 15) / 2; // 7.5 s max unbroken clause
const LONG_VALLEY_SEARCH_START: usize = SR * 5; // start searching micro-pause/energy valley at 5.0 s
const CLAUSE_PAD_SAMPLES: usize = SR / 7; // ~143 ms edge pad

// Bounded per-clause & sliding-window acoustic language identification parameters.
const LID_WINDOW_SAMPLES: usize = (SR * 23) / 20; // 1.15 s Fast-mode window (~57 Whisper encoder frames)
const LID_WINDOW_HOP_SAMPLES: usize = (SR * 11) / 20; // 0.55 s hop
const MAX_LID_WINDOWS: usize = 12;
const MID_CLAUSE_REDETECT_VOICED_STEP: usize = SR; // check trailing window every ~1.0 s of new speech
const MAX_CLAUSE_SAMPLES_HARD: usize = SR * 30;
const FINAL_REFINE_MAX_SAMPLES: usize = SR * 12;

const TRI_LID_CANDIDATES: &[&str] = &["ar", "en", "fr"];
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

    fn idx(self) -> usize {
        match self {
            PackKey::Ar => 0,
            PackKey::En => 1,
            PackKey::Fr => 2,
        }
    }
}

const ALL_PACKS: [PackKey; 3] = [PackKey::Ar, PackKey::En, PackKey::Fr];

#[derive(Clone, Copy, Debug, Default)]
struct LidScores {
    ar: f32,
    en: f32,
    fr: f32,
    bin_en: f32,
    bin_fr: f32,
}

impl LidScores {
    fn score_of(self, pack: PackKey) -> f32 {
        match pack {
            PackKey::Ar => self.ar,
            PackKey::En => self.en,
            PackKey::Fr => self.fr,
        }
    }

    /// Resolves primary pack taking binary EN-vs-FR ratio into account when Latin beats Arabic.
    fn primary(self) -> (PackKey, f32) {
        if self.ar >= self.en && self.ar >= self.fr {
            return (PackKey::Ar, self.ar);
        }
        let latin_mass = (self.en + self.fr).max(0.01);
        if self.bin_fr > self.bin_en {
            (PackKey::Fr, self.fr.max(latin_mass * self.bin_fr))
        } else {
            (PackKey::En, self.en.max(latin_mass * self.bin_en))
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

fn lang_code_for_pack(pack: PackKey, ar_default: &str) -> String {
    match pack {
        PackKey::Ar => ar_default.to_string(),
        PackKey::En => "en".to_string(),
        PackKey::Fr => "fr".to_string(),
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
                    .map(|n| n.get().clamp(2, 4))
                    .unwrap_or(2)
            });
        let max_loaded_packs = std::env::var("ASR_MAX_LOADED_PACKS")
            .ok()
            .and_then(|v| v.parse::<usize>().ok())
            .map(|n| n.clamp(1, 3))
            .unwrap_or(3);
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

struct CachedVad {
    vad: Arc<Vad>,
    last_used: Instant,
}

struct ModelStore {
    cfg: Config,
    packs: Mutex<HashMap<PackKey, CachedPack>>,
    lid: Mutex<Option<CachedLid>>,
    vad: Mutex<Option<CachedVad>>,
}

impl ModelStore {
    fn new(cfg: Config) -> Self {
        Self {
            cfg,
            packs: Mutex::new(HashMap::new()),
            lid: Mutex::new(None),
            vad: Mutex::new(None),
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

    /// Preloads tiny Silero VAD and tinylid concurrently when a voice session opens
    /// so the very first speech burst never stalls waiting for model initialization.
    fn warm_core(self: &Arc<Self>) {
        let s1 = Arc::clone(self);
        thread::spawn(move || {
            let _ = s1.get_vad();
            let _ = s1.get_lid();
        });
    }

    fn get_vad(&self) -> Result<Arc<Vad>, String> {
        {
            let mut slot = self.vad.lock().unwrap_or_else(|e| e.into_inner());
            if let Some(cached) = slot.as_mut() {
                cached.last_used = Instant::now();
                return Ok(Arc::clone(&cached.vad));
            }
        }
        let vad_bytes = std::fs::read(self.cfg.models_dir.join("silero_vad.onnx"))
            .map_err(|e| format!("Failed reading silero_vad.onnx: {e}"))?;
        let vad = Vad::from_onnx(&vad_bytes).map_err(|e| format!("Failed loading silero_vad.onnx: {e}"))?;
        let arc = Arc::new(vad);
        let mut slot = self.vad.lock().unwrap_or_else(|e| e.into_inner());
        *slot = Some(CachedVad {
            vad: Arc::clone(&arc),
            last_used: Instant::now(),
        });
        Ok(arc)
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

    /// Runs tinylid ONCE in Mode::Fast and computes both restricted {ar, en, fr}
    /// and restricted binary {en, fr} posteriors in microseconds.
    fn score_lid_window(&self, pcm: &[f32], apply_vad: bool) -> Option<LidScores> {
        if pcm.len() < 1600 {
            return None;
        }
        let lid = self.get_lid().ok()?;
        let capped = if pcm.len() > SR * 30 { &pcm[..SR * 30] } else { pcm };
        let speech_buf = if apply_vad { lid.speech(capped) } else { None };
        let input = match speech_buf.as_deref() {
            Some(s) if !s.is_empty() => s,
            _ => capped,
        };
        if input.len() < 1200 {
            return None;
        }
        let raw_probs = lid.predict_parallel(input, tinyasr::lid::Mode::Fast);
        let tri = lid.restrict(&raw_probs, TRI_LID_CANDIDATES);
        let lat = lid.restrict(&raw_probs, LATIN_LID_CANDIDATES);
        let langs = lid.languages();
        if langs.is_empty() {
            // Fallback for mock tests where languages() is empty
            let top_tri = lid.top(&tri, 3);
            let mut scores = LidScores::default();
            for (code, p) in top_tri {
                let low = code.to_ascii_lowercase();
                if low.starts_with("ar") {
                    scores.ar = p;
                } else if low.starts_with("en") {
                    scores.en = p;
                } else if low.starts_with("fr") {
                    scores.fr = p;
                }
            }
            let sum_l = (scores.en + scores.fr).max(1e-5);
            scores.bin_en = scores.en / sum_l;
            scores.bin_fr = scores.fr / sum_l;
            return Some(scores);
        }
        Some(extract_lid_scores(langs, &tri, &lat))
    }

    fn detect_lang(&self, pcm: &[f32]) -> (PackKey, String, f32) {
        let Some(scores) = self.score_lid_window(pcm, true) else {
            return (PackKey::Ar, self.cfg.ar_default.clone(), 0.0);
        };
        let (pack, prob) = scores.primary();
        (pack, lang_code_for_pack(pack, &self.cfg.ar_default), prob)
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
        {
            let mut slot = self.vad.lock().unwrap_or_else(|e| e.into_inner());
            if let Some(cached) = slot.as_ref() {
                if now.duration_since(cached.last_used) >= self.cfg.idle_unload {
                    *slot = None;
                }
            }
        }
    }
}

fn extract_lid_scores(langs: &[String], tri_probs: &[f32], lat_probs: &[f32]) -> LidScores {
    let mut ar = 0.0f32;
    let mut en = 0.0f32;
    let mut fr = 0.0f32;
    for (i, code) in langs.iter().enumerate() {
        let p = tri_probs.get(i).copied().unwrap_or(0.0);
        if code.eq_ignore_ascii_case("ar") {
            ar = ar.max(p);
        } else if code.eq_ignore_ascii_case("en") {
            en = en.max(p);
        } else if code.eq_ignore_ascii_case("fr") {
            fr = fr.max(p);
        }
    }
    let tri_sum = ar + en + fr;
    if tri_sum > 1e-4 {
        ar /= tri_sum;
        en /= tri_sum;
        fr /= tri_sum;
    }

    let mut ben = 0.0f32;
    let mut bfr = 0.0f32;
    for (i, code) in langs.iter().enumerate() {
        let p = lat_probs.get(i).copied().unwrap_or(0.0);
        if code.eq_ignore_ascii_case("en") {
            ben = ben.max(p);
        } else if code.eq_ignore_ascii_case("fr") {
            bfr = bfr.max(p);
        }
    }
    let lat_sum = ben + bfr;
    let (bin_en, bin_fr) = if lat_sum > 1e-4 {
        (ben / lat_sum, bfr / lat_sum)
    } else {
        let esum = (en + fr).max(1e-4);
        (en / esum, fr / esum)
    };
    LidScores { ar, en, fr, bin_en, bin_fr }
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

/// Joins finalized clause strings smoothly into natural text.
/// Preserves sentence-ending stops after long pauses (>= 950 ms) or at EOF;
/// strips artificial mid-sentence trailing dots between tight breath-group clauses (< 950 ms).
fn join_clauses(clauses: &[(String, bool)]) -> String {
    let mut out = String::new();
    let total = clauses.len();
    for (i, (raw, keep_terminal_punct)) in clauses.iter().enumerate() {
        let trimmed = raw.trim();
        if trimmed.is_empty() {
            continue;
        }
        let is_last = i + 1 == total;
        let part: std::borrow::Cow<'_, str> = if !is_last && !*keep_terminal_punct {
            std::borrow::Cow::Borrowed(trimmed.trim_end_matches(|c| matches!(c, '.' | '。')))
        } else {
            std::borrow::Cow::Borrowed(trimmed)
        };
        if part.is_empty() {
            continue;
        }
        if !out.is_empty() && !out.ends_with('\n') {
            out.push(' ');
        }
        out.push_str(&part);
    }
    out
}

#[derive(Clone, Debug)]
struct TidWindow {
    start_s: f32,
    end_s: f32,
    scores: LidScores,
}

fn scan_clause_windows(store: &ModelStore, pcm: &[f32]) -> (LidScores, Vec<TidWindow>) {
    let global = store.score_lid_window(pcm, true).unwrap_or_default();
    if pcm.len() <= (SR * 3) / 2 {
        let end_s = (pcm.len() as f32) / (SR as f32);
        return (
            global,
            vec![TidWindow { start_s: 0.0, end_s, scores: global }],
        );
    }

    let capped = if pcm.len() > MAX_CLAUSE_SAMPLES_HARD {
        &pcm[..MAX_CLAUSE_SAMPLES_HARD]
    } else {
        pcm
    };
    let n = capped.len();
    let step = ((n.saturating_sub(LID_WINDOW_SAMPLES)) / (MAX_LID_WINDOWS.saturating_sub(1)).max(1))
        .max(LID_WINDOW_HOP_SAMPLES);

    let mut windows = Vec::new();
    let mut pos = 0usize;
    while pos < n {
        let end = (pos + LID_WINDOW_SAMPLES).min(n);
        if end - pos >= (SR * 11) / 20 {
            let slice = &capped[pos..end];
            // Only evaluate windows that actually contain audible vocal energy
            let rms_sq = slice.iter().map(|s| s * s).sum::<f32>() / (slice.len() as f32);
            if rms_sq > 0.00004 {
                if let Some(sc) = store.score_lid_window(slice, false) {
                    windows.push(TidWindow {
                        start_s: (pos as f32) / (SR as f32),
                        end_s: (end as f32) / (SR as f32),
                        scores: sc,
                    });
                }
            }
        }
        if end == n {
            break;
        }
        pos += step;
    }

    if windows.is_empty() {
        let end_s = (n as f32) / (SR as f32);
        windows.push(TidWindow { start_s: 0.0, end_s, scores: global });
    }
    (global, windows)
}

fn eval_lid_at(windows: &[TidWindow], global: LidScores, t_s: f32) -> LidScores {
    if windows.is_empty() {
        return global;
    }
    let mut w_sum = 0.0f32;
    let mut ar = 0.0f32;
    let mut en = 0.0f32;
    let mut fr = 0.0f32;
    let mut bin_en = 0.0f32;
    let mut bin_fr = 0.0f32;
    for win in windows {
        let mid = 0.5 * (win.start_s + win.end_s);
        let dist = (t_s - mid).abs();
        let half = (0.5 * (win.end_s - win.start_s)).max(0.45);
        let inside_bonus = if t_s >= win.start_s && t_s <= win.end_s { 1.35 } else { 1.0 };
        let w = (1.0 - (dist / (half + 0.65))).max(0.05) * inside_bonus;
        w_sum += w;
        ar += w * win.scores.ar;
        en += w * win.scores.en;
        fr += w * win.scores.fr;
        bin_en += w * win.scores.bin_en;
        bin_fr += w * win.scores.bin_fr;
    }
    if w_sum <= 1e-5 {
        return global;
    }
    LidScores {
        ar: ar / w_sum,
        en: en / w_sum,
        fr: fr / w_sum,
        bin_en: bin_en / w_sum,
        bin_fr: bin_fr / w_sum,
    }
}

fn select_candidate_packs(
    global: LidScores,
    windows: &[TidWindow],
    hint: Option<PackKey>,
) -> Vec<PackKey> {
    let (primary, p_dom) = global.primary();
    let mut active = [false; 3];
    active[primary.idx()] = true;

    let mut max_win = [0.0f32; 3];
    let mut min_dom = 1.0f32;
    for w in windows {
        max_win[0] = max_win[0].max(w.scores.ar);
        max_win[1] = max_win[1].max(w.scores.en);
        max_win[2] = max_win[2].max(w.scores.fr);
        min_dom = min_dom.min(w.scores.score_of(primary));
    }

    // Fast monolingual shortcut: high global confidence + every sliding window agrees + clear EN/FR margin.
    let latin_clear = primary == PackKey::Ar
        || (if primary == PackKey::En { global.bin_en } else { global.bin_fr }) >= 0.88;
    if p_dom >= 0.85 && min_dom >= 0.72 && latin_clear {
        return vec![primary];
    }

    for pack in ALL_PACKS {
        if pack == primary {
            continue;
        }
        let g = global.score_of(pack);
        let peak = max_win[pack.idx()];
        if g >= 0.14 || peak >= 0.25 {
            active[pack.idx()] = true;
        }
    }

    // Ensure ambiguous EN <-> FR always evaluates both Latin packs.
    if active[PackKey::En.idx()] || active[PackKey::Fr.idx()] {
        let en_fr_margin = (global.bin_en - global.bin_fr).abs();
        if en_fr_margin < 0.56 || max_win[PackKey::En.idx()] >= 0.22 && max_win[PackKey::Fr.idx()] >= 0.22 {
            active[PackKey::En.idx()] = true;
            active[PackKey::Fr.idx()] = true;
        }
    }

    if let Some(h) = hint {
        if h != primary && (global.score_of(h) >= 0.12 || max_win[h.idx()] >= 0.20) {
            active[h.idx()] = true;
        }
    }

    let mut out = vec![primary];
    for pack in ALL_PACKS {
        if pack != primary && active[pack.idx()] {
            out.push(pack);
        }
    }
    out
}

/// Scores how strongly a decoded Latin-script transcript matches real English vs French vocabulary.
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
        "bonjour", "bonsoir", "salut", "coucou", "merci", "beaucoup", "oui", "non", "je", "tu", "il", "elle",
        "nous", "vous", "ils", "elles", "suis", "appelle", "veux", "peux", "pouvez", "voudrais",
        "vais", "vas", "va", "bien", "très", "tres", "comment", "pourquoi", "quand", "combien",
        "avec", "pour", "dans", "sur", "sans", "chez", "une", "un", "des", "les", "est", "sont",
        "pas", "plus", "cette", "notre", "votre", "faire", "fais", "créer", "creer", "modifier", "supprimer",
        "entreprise", "agent", "agents", "compétence", "compétences", "ça", "ca", "mon", "ma", "mes",
        "au", "aux", "du", "de", "la", "le", "et", "ou", "mais", "donc", "svp", "revoir", "alors",
        "parce", "rapide", "réponse", "réponses", "client", "clients", "français", "arabe", "anglais",
        "problème", "solution", "système", "modèle", "besoin", "tout", "tous", "aussi", "même", "maintenant",
    ];
    const EN_WORDS: &[&str] = &[
        "hello", "hi", "hey", "thanks", "thank", "yes", "no", "the", "and", "or", "but", "for",
        "with", "from", "into", "about", "this", "that", "these", "those", "what", "which", "who",
        "when", "where", "why", "how", "can", "could", "would", "should", "will", "want", "need",
        "like", "make", "create", "build", "edit", "update", "delete", "show", "list", "please",
        "you", "your", "our", "my", "me", "we", "they", "is", "are", "was", "were", "am", "be",
        "have", "has", "had", "do", "does", "did", "not", "very", "good", "name", "company", "skill",
        "skills", "trading", "support", "help", "it", "its", "of", "to", "in", "on", "at",
        "agent", "agents", "dashboard", "workflow", "prompt", "provider", "providers", "settings",
        "memory", "server", "docker", "backend", "frontend", "deploy", "api", "chat", "bot", "voice",
        "code", "files", "search", "web", "email", "github", "whatsapp", "telegram", "reasoning",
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

fn strip_word_punct(s: &str) -> String {
    s.trim_matches(|c: char| !c.is_alphanumeric() && !('\u{0600}'..='\u{06FF}').contains(&c))
        .to_string()
}

fn has_arabic_letters(s: &str) -> bool {
    s.chars().any(|c| ('\u{0600}'..='\u{06FF}').contains(&c) || ('\u{0750}'..='\u{077F}').contains(&c))
}

fn has_latin_letters(s: &str) -> bool {
    s.chars().any(|c| c.is_ascii_alphabetic() || ('\u{00C0}'..='\u{024F}').contains(&c))
}

fn has_distinct_arabic_consonant(s: &str) -> bool {
    s.chars()
        .any(|c| matches!(c, 'ع' | 'غ' | 'ح' | 'خ' | 'ص' | 'ض' | 'ظ' | 'ذ' | 'ث' | 'ق'))
}

fn is_core_arabic_word(s: &str) -> bool {
    let clean = strip_word_punct(s);
    if clean.is_empty() {
        return false;
    }
    const CORE_AR: &[&str] = &[
        "في", "من", "على", "مع", "عن", "إلى", "الى", "بس", "ده", "دي", "دول", "كده", "ليه", "إيه", "ايه",
        "فين", "امتى", "إزاي", "ازاي", "عشان", "علشان", "عاوز", "عايز", "محتاج", "أعمل", "اعمل", "اعمله",
        "تعمل", "يعمل", "يكون", "تكون", "جديد", "جديدة", "كويس", "كويسة", "تمام", "جدا", "جداً", "أوي", "اوي",
        "ممكن", "لازم", "شركة", "وكيل", "وكلاء", "عملاء", "عميل", "طلبات", "طلب", "اللي", "اللى", "هو", "هي",
        "هم", "احنا", "إحنا", "انت", "أنت", "انتا", "أنا", "انا", "بتاع", "بتاعت", "بتوع", "كل", "حاجة", "كلام",
        "مشكلة", "مشاكل", "طريقة", "عربي", "انجليزي", "إنجليزي", "فرنساوي", "فرنسي", "بنفس", "تتكلم", "اتكلم",
        "يتكلم", "اللغة", "اللغات", "التلات", "ثلاث", "جملة", "كلمة", "كلمات", "النص", "نفس", "سريع", "جدا",
        "دقة", "سرعة", "العملاء", "النظام", "الشركة", "أهلا", "أهلاً", "مرحبا", "مرحباً", "سلام", "السلام",
        "عليكم", "صباح", "مساء", "الخير", "شكرا", "شكراً", "من", "فضل", "فضلك", "لو", "سمحت", "واحد", "اتنين",
    ];
    if CORE_AR.contains(&clean.as_str()) {
        return true;
    }
    // Also strip single-letter Egyptian proclitic ("و" / "ب" / "ل") or "ال" prefix before checking core set.
    let stripped = clean
        .strip_prefix("ال")
        .or_else(|| clean.strip_prefix('و'))
        .or_else(|| clean.strip_prefix('ب'))
        .or_else(|| clean.strip_prefix('ل'));
    if let Some(rest) = stripped {
        if rest.chars().count() >= 2 && CORE_AR.contains(&rest) {
            return true;
        }
    }
    false
}

/// Extracts a coarse phonetic consonant skeleton from Arabic transliteration text.
fn ar_phonetic_skeleton(s: &str) -> Vec<char> {
    let mut out = Vec::new();
    let push_uniq = |out: &mut Vec<char>, c: char| {
        if out.last().copied() != Some(c) {
            out.push(c);
        }
    };
    for ch in s.chars() {
        match ch {
            'ب' | 'پ' => push_uniq(&mut out, 'b'),
            'ف' | 'ڤ' => push_uniq(&mut out, 'f'),
            'م' => push_uniq(&mut out, 'm'),
            'ت' | 'ط' | 'ث' => push_uniq(&mut out, 't'),
            'د' | 'ض' => push_uniq(&mut out, 'd'),
            'س' | 'ص' => push_uniq(&mut out, 's'),
            'ز' | 'ذ' | 'ظ' => push_uniq(&mut out, 'z'),
            'ش' => push_uniq(&mut out, 'S'),
            'ج' => push_uniq(&mut out, 'j'),
            'ك' | 'ق' => push_uniq(&mut out, 'k'),
            'ل' => push_uniq(&mut out, 'l'),
            'ر' => push_uniq(&mut out, 'r'),
            'ن' => push_uniq(&mut out, 'n'),
            'ه' | 'ة' => push_uniq(&mut out, 'h'),
            _ => {}
        }
    }
    out
}

/// Extracts a coarse phonetic consonant skeleton from English or French text,
/// matching the Arabic phoneme mapping (`p`~`b`, `v`~`f`, `g`/`j` soft, `sh`/`ch`->`'S'`).
fn latin_phonetic_skeleton(s: &str) -> Vec<char> {
    let chars: Vec<char> = s
        .to_lowercase()
        .chars()
        .map(|c| match c {
            'à' | 'â' | 'ä' => 'a',
            'é' | 'è' | 'ê' | 'ë' => 'e',
            'î' | 'ï' => 'i',
            'ô' | 'ö' => 'o',
            'ù' | 'û' | 'ü' => 'u',
            'ç' => 's',
            'œ' => 'e',
            other => other,
        })
        .collect();
    let mut out = Vec::new();
    let push_uniq = |out: &mut Vec<char>, c: char| {
        if out.last().copied() != Some(c) {
            out.push(c);
        }
    };
    let mut i = 0;
    while i < chars.len() {
        let c = chars[i];
        let next = chars.get(i + 1).copied();
        let next2 = chars.get(i + 2).copied();
        match (c, next) {
            ('s', Some('h')) | ('c', Some('h')) => {
                push_uniq(&mut out, 'S');
                i += 2;
                continue;
            }
            ('t', Some('i')) if matches!(next2, Some('o' | 'a' | 'e')) => {
                push_uniq(&mut out, 'S');
                i += 2;
                continue;
            }
            ('p', Some('h')) => {
                push_uniq(&mut out, 'f');
                i += 2;
                continue;
            }
            ('t', Some('h')) => {
                push_uniq(&mut out, 't');
                i += 2;
                continue;
            }
            ('q', Some('u')) => {
                push_uniq(&mut out, 'k');
                i += 2;
                continue;
            }
            ('c', Some('e' | 'i' | 'y')) => push_uniq(&mut out, 's'),
            ('g', Some('e' | 'i' | 'y')) => push_uniq(&mut out, 'j'),
            ('b' | 'p', _) => push_uniq(&mut out, 'b'),
            ('f' | 'v', _) => push_uniq(&mut out, 'f'),
            ('c' | 'k' | 'q', _) => push_uniq(&mut out, 'k'),
            ('g' | 'j', _) => push_uniq(&mut out, 'j'),
            ('m', _) => push_uniq(&mut out, 'm'),
            ('t', _) => push_uniq(&mut out, 't'),
            ('d', _) => push_uniq(&mut out, 'd'),
            ('s' | 'x', _) => push_uniq(&mut out, 's'),
            ('z', _) => push_uniq(&mut out, 'z'),
            ('l', _) => push_uniq(&mut out, 'l'),
            ('r', _) => push_uniq(&mut out, 'r'),
            ('n', _) => push_uniq(&mut out, 'n'),
            ('h', _) if i == 0 => push_uniq(&mut out, 'h'),
            _ => {}
        }
        i += 1;
    }
    out
}

fn skeleton_match(a: &[char], b: &[char]) -> f32 {
    if a.is_empty() || b.is_empty() {
        return 0.0;
    }
    let matches_char = |x: char, y: char| {
        x == y || matches!((x, y), ('j', 'k') | ('k', 'j') | ('d', 't') | ('t', 'd') | ('s', 'z') | ('z', 's'))
    };
    let mut dp = vec![vec![0usize; b.len() + 1]; a.len() + 1];
    for i in 0..a.len() {
        for j in 0..b.len() {
            if matches_char(a[i], b[j]) {
                dp[i + 1][j + 1] = dp[i][j] + 1;
            } else {
                dp[i + 1][j + 1] = dp[i + 1][j].max(dp[i][j + 1]);
            }
        }
    }
    let lcs = dp[a.len()][b.len()] as f32;
    (2.0 * lcs) / ((a.len() + b.len()) as f32)
}

fn is_clean_latin_token(s: &str) -> bool {
    let clean = strip_word_punct(s);
    if !has_latin_letters(&clean) {
        return false;
    }
    let low = clean.to_ascii_lowercase();
    if matches!(low.as_str(), "uh" | "um" | "hm" | "hmm" | "mm" | "ah" | "er" | "eh" | "ha") {
        return false;
    }
    clean.chars().count() >= 2
}

/// Checks if a sequence of Arabic words phonetically transliterates an English/French word or phrase.
fn cross_script_translit_score(ar_words: &[&Word], latin_words: &[&Word]) -> f32 {
    if ar_words.is_empty() || latin_words.is_empty() {
        return 0.0;
    }
    let ar_joined: String = ar_words.iter().map(|w| w.text.as_str()).collect::<Vec<_>>().join(" ");
    let lat_joined: String = latin_words.iter().map(|w| w.text.as_str()).collect::<Vec<_>>().join(" ");
    if has_distinct_arabic_consonant(&ar_joined) || is_core_arabic_word(&ar_joined) {
        return 0.0;
    }
    // Strip common Arabic proclitic "لل" / "ال" / "ب" if attaching a borrowed word ("للداشبورد" -> "dashboard")
    let ar_norm = ar_joined.trim();
    let ar_stripped = ar_norm
        .strip_prefix("لل")
        .or_else(|| ar_norm.strip_prefix("ال"))
        .or_else(|| ar_norm.strip_prefix("ب"))
        .unwrap_or(ar_norm);
    let sk_ar = ar_phonetic_skeleton(ar_stripped);
    let sk_lat = latin_phonetic_skeleton(&lat_joined);
    if sk_ar.len() < 2 || sk_lat.len() < 2 {
        return 0.0;
    }
    skeleton_match(&sk_ar, &sk_lat)
}

fn words_in_window<'a>(words: &'a [Word], t0: f32, t1: f32) -> Vec<&'a Word> {
    let span_dur = (t1 - t0).max(0.05);
    words
        .iter()
        .filter(|w| {
            let w_dur = (w.end - w.start).max(0.02);
            let overlap = w.end.min(t1) - w.start.max(t0);
            let mid = 0.5 * (w.start + w.end);
            let min_req = (span_dur.min(w_dur) * 0.35).max(0.04);
            overlap >= min_req || (mid >= t0 + 0.01 && mid <= t1 - 0.01)
        })
        .collect()
}

fn is_latin_lexical_word(text: &str) -> bool {
    let clean = strip_word_punct(text).to_lowercase();
    if clean.chars().count() < 2 {
        return false;
    }
    lexical_lang_score(&clean, PackKey::En) > 0.03 || lexical_lang_score(&clean, PackKey::Fr) > 0.03
}

/// Fuses time-aligned word streams decoded in parallel from `{Ar, En, Fr}` packs on one clause.
/// Guarantees non-overlapping monotonic time ownership across words and zero duplicated loanwords.
fn merge_trilingual_words(
    streams: &HashMap<PackKey, Vec<Word>>,
    windows: &[TidWindow],
    global: LidScores,
    primary: PackKey,
) -> (Vec<Word>, PackKey) {
    // 1) Latin-only fast disambiguation / EN-FR span stitching
    if !streams.contains_key(&PackKey::Ar) {
        let en_ws = streams.get(&PackKey::En);
        let fr_ws = streams.get(&PackKey::Fr);
        return match (en_ws, fr_ws) {
            (Some(ew), None) => (ew.clone(), PackKey::En),
            (None, Some(fw)) => (fw.clone(), PackKey::Fr),
            (Some(ew), Some(fw)) => {
                let en_txt = join_words(ew);
                let fr_txt = join_words(fw);
                let max_en = windows.iter().map(|w| w.scores.bin_en).fold(0.0f32, f32::max);
                let max_fr = windows.iter().map(|w| w.scores.bin_fr).fold(0.0f32, f32::max);
                let is_mixed_en_fr = windows.len() >= 2 && max_en >= 0.62 && max_fr >= 0.62
                    && ew.len() >= 3 && fw.len() >= 3;
                if !is_mixed_en_fr {
                    let first = if global.bin_fr > global.bin_en { PackKey::Fr } else { PackKey::En };
                    let (wp, _, _, _) = pick_best_latin_candidate(
                        first,
                        first.as_str().into(),
                        if first == PackKey::Fr { fr_txt.clone() } else { en_txt.clone() },
                        if first == PackKey::Fr { global.bin_fr } else { global.bin_en },
                        if first == PackKey::Fr { PackKey::En } else { PackKey::Fr },
                        if first == PackKey::Fr { "en".into() } else { "fr".into() },
                        if first == PackKey::Fr { en_txt } else { fr_txt },
                    );
                    return (
                        streams.get(&wp).cloned().unwrap_or_default(),
                        wp,
                    );
                }
                // Intra-clause EN + FR switch: pick per-word interval winner with clean EN/FR lexical + LID priors.
                let base_pack = if global.bin_fr > global.bin_en { PackKey::Fr } else { PackKey::En };
                let other_pack = if base_pack == PackKey::Fr { PackKey::En } else { PackKey::Fr };
                let base_ws = if base_pack == PackKey::Fr { fw } else { ew };
                let other_ws = if base_pack == PackKey::Fr { ew } else { fw };
                let mut assignments: Vec<PackKey> = Vec::with_capacity(base_ws.len());
                for w in base_ws {
                    let mid = 0.5 * (w.start + w.end);
                    let sc = eval_lid_at(windows, global, mid);
                    let cand_other = words_in_window(other_ws, w.start - 0.08, w.end + 0.08);
                    let other_txt = cand_other.iter().map(|x| x.text.as_str()).collect::<Vec<_>>().join(" ");
                    let base_lex = lexical_lang_score(&w.text, base_pack);
                    let other_lex = lexical_lang_score(&other_txt, other_pack);
                    let base_sc = (if base_pack == PackKey::Fr { sc.bin_fr } else { sc.bin_en }) + base_lex * 0.7;
                    let other_sc = (if other_pack == PackKey::Fr { sc.bin_fr } else { sc.bin_en }) + other_lex * 0.7;
                    if other_sc > base_sc + 0.16 && !cand_other.is_empty() {
                        assignments.push(other_pack);
                    } else {
                        assignments.push(base_pack);
                    }
                }
                let merged = stitch_partitioned_words(base_ws, base_pack, &assignments, streams);
                (merged, base_pack)
            }
            (None, None) => (Vec::new(), primary),
        };
    }

    // 2) Mixed Arabic + {En, Fr} stream alignment
    let Some(base_ws) = streams.get(&primary).filter(|w| !w.is_empty()) else {
        for p in ALL_PACKS {
            if let Some(ws) = streams.get(&p).filter(|w| !w.is_empty()) {
                return (ws.clone(), p);
            }
        }
        return (Vec::new(), primary);
    };

    let mut assignments = vec![primary; base_ws.len()];
    if primary == PackKey::Ar {
        for (idx, w) in base_ws.iter().enumerate() {
            let clean = strip_word_punct(&w.text);
            if clean.is_empty() || !has_arabic_letters(&clean) {
                continue;
            }
            let mid = 0.5 * (w.start + w.end);
            let sc = eval_lid_at(windows, global, mid);
            let core_ar = is_core_arabic_word(&clean) || has_distinct_arabic_consonant(&clean);

            // Evaluate En vs Fr strictly overlapping this word's acoustic interval.
            let mut best_latin: Option<(PackKey, f32)> = None;
            for lpack in [PackKey::En, PackKey::Fr] {
                let Some(lws) = streams.get(&lpack) else {
                    continue;
                };
                let cand = words_in_window(lws, w.start, w.end);
                let valid_cand: Vec<&Word> = cand.into_iter().filter(|cw| is_clean_latin_token(&cw.text)).collect();
                if valid_cand.is_empty() {
                    continue;
                }
                let lat_txt = valid_cand.iter().map(|cw| cw.text.as_str()).collect::<Vec<_>>().join(" ");
                let bin_p = if lpack == PackKey::Fr { sc.bin_fr } else { sc.bin_en };
                let lex = lexical_lang_score(&lat_txt, lpack).max(-0.2);
                let sk_sim = cross_script_translit_score(&[w], &valid_cand);
                let p_lat = sc.score_of(lpack);

                let allow_switch = if core_ar {
                    // Only overwrite core/distinct Arabic if Arabic acoustic energy in this region is nearly absent
                    // and Latin strongly claims a real English/French word.
                    sc.ar < 0.20 && (sc.en + sc.fr) >= 0.72 && (lex > 0.10 || p_lat >= 0.60)
                } else {
                    let pure_latin_island = sc.ar < 0.26 && (sc.en + sc.fr) >= 0.64 && p_lat >= 0.35;
                    let translit_hit = sk_sim >= 0.68
                        && (p_lat >= 0.14 || global.score_of(lpack) >= 0.14)
                        && valid_cand.iter().any(|cw| strip_word_punct(&cw.text).chars().count() >= 3);
                    let lexical_hit = is_latin_lexical_word(&lat_txt)
                        && (sc.en + sc.fr) >= 0.22
                        && sk_sim >= 0.48;
                    pure_latin_island || translit_hit || lexical_hit
                };

                if allow_switch {
                    let score = bin_p * 0.65 + lex * 0.65 + sk_sim * 0.55 + p_lat * 0.50;
                    if best_latin.is_none_or(|(_, prev)| score > prev) {
                        best_latin = Some((lpack, score));
                    }
                }
            }
            if let Some((chosen, _)) = best_latin {
                assignments[idx] = chosen;
            }
        }
    } else {
        // Primary is En or Fr: watch for Arabic terms/clauses inside Latin speech, AND EN<->FR switches
        let alt_latin = if primary == PackKey::Fr { PackKey::En } else { PackKey::Fr };
        for (idx, w) in base_ws.iter().enumerate() {
            let mid = 0.5 * (w.start + w.end);
            let sc = eval_lid_at(windows, global, mid);
            if let Some(ar_ws) = streams.get(&PackKey::Ar) {
                let cand_ar = words_in_window(ar_ws, w.start, w.end);
                let has_ar_words = cand_ar.iter().any(|cw| has_arabic_letters(&cw.text));
                if has_ar_words {
                    let ar_strong = sc.ar > sc.score_of(primary) + 0.08 && sc.ar >= 0.42;
                    let base_unknown = !is_latin_lexical_word(&w.text) && sc.ar >= 0.28 && sc.ar + 0.06 >= sc.score_of(primary);
                    if ar_strong || base_unknown {
                        assignments[idx] = PackKey::Ar;
                        continue;
                    }
                }
            }
            if let Some(other_ws) = streams.get(&alt_latin) {
                let cand = words_in_window(other_ws, w.start, w.end);
                let other_txt = cand.iter().map(|x| x.text.as_str()).collect::<Vec<_>>().join(" ");
                let p_cur = if primary == PackKey::Fr { sc.bin_fr } else { sc.bin_en };
                let p_alt = if alt_latin == PackKey::Fr { sc.bin_fr } else { sc.bin_en };
                let lex_cur = lexical_lang_score(&w.text, primary);
                let lex_alt = lexical_lang_score(&other_txt, alt_latin);
                if (p_alt + lex_alt * 0.7) > (p_cur + lex_cur * 0.7) + 0.16 && !cand.is_empty() {
                    assignments[idx] = alt_latin;
                }
            }
        }
    }

    let merged = stitch_partitioned_words(base_ws, primary, &assignments, streams);
    (merged, primary)
}

/// Assembles non-overlapping words from assigned per-word language partitions.
/// Preserves original Arabic prefix particles ("لل" / "ال") cleanly when followed by a switched Latin term.
fn stitch_partitioned_words(
    base_ws: &[Word],
    base_pack: PackKey,
    assignments: &[PackKey],
    streams: &HashMap<PackKey, Vec<Word>>,
) -> Vec<Word> {
    if base_ws.is_empty() || assignments.len() != base_ws.len() {
        return base_ws.to_vec();
    }
    // Smooth isolated 1-word EN<->FR noise spikes surrounded on both sides by the same non-Arabic pack.
    let mut smoothed = assignments.to_vec();
    for i in 1..smoothed.len().saturating_sub(1) {
        if smoothed[i] != smoothed[i - 1] && smoothed[i - 1] == smoothed[i + 1]
            && smoothed[i] != PackKey::Ar && smoothed[i - 1] != PackKey::Ar
        {
            smoothed[i] = smoothed[i - 1];
        }
    }

    let mut out: Vec<Word> = Vec::new();
    let mut i = 0usize;
    while i < base_ws.len() {
        let pack = smoothed[i];
        let mut j = i + 1;
        while j < base_ws.len() && smoothed[j] == pack {
            j += 1;
        }
        if pack == base_pack {
            for k in i..j {
                let mut wk = base_ws[k].clone();
                if k == j - 1 && j < base_ws.len() && smoothed[j] != pack {
                    // Remove sentence-ending dot right before a switched mid-clause language island.
                    let clean_w = wk.text.trim_end_matches(|c| matches!(c, '.' | ',' | '،' | '。'));
                    if !clean_w.is_empty() {
                        wk.text = clean_w.to_string();
                    }
                }
                out.push(wk);
            }
        } else if let Some(alt_ws) = streams.get(&pack) {
            let span_start = base_ws[i].start;
            let span_end = base_ws[j - 1].end;
            let bound_l = if i == 0 {
                0.0
            } else {
                0.5 * (base_ws[i - 1].end + span_start)
            };
            let bound_r = if j >= base_ws.len() {
                f32::INFINITY
            } else {
                0.5 * (span_end + base_ws[j].start)
            };
            let mut picked: Vec<Word> = alt_ws
                .iter()
                .filter(|w| {
                    let mid = 0.5 * (w.start + w.end);
                    let keep_ok = pack == PackKey::Ar || is_clean_latin_token(&w.text);
                    keep_ok && mid >= bound_l && mid <= bound_r
                })
                .cloned()
                .collect();
            if picked.is_empty() {
                // Fall back to base words if alternate stream omitted the interval.
                picked = base_ws[i..j].to_vec();
            } else if j < base_ws.len() {
                if let Some(last) = picked.last_mut() {
                    let clean_w = last.text.trim_end_matches(|c| matches!(c, '.' | ',' | '،' | '。'));
                    if !clean_w.is_empty() {
                        last.text = clean_w.to_string();
                    }
                }
            }
            out.extend(picked);
        } else {
            out.extend(base_ws[i..j].iter().cloned());
        }
        i = j;
    }
    out
}

fn decode_words(models: &Models, lang: &str, pcm: &[f32], beam: usize) -> Result<Vec<Word>, String> {
    let mut tx = Transcription::new(models, lang, beam)?;
    let mut words: Vec<Word> = Vec::new();
    for chunk in pcm.chunks(SR * 4) {
        tx.push(chunk);
        for piece in tx.by_ref() {
            words.extend(piece);
        }
    }
    tx.finish();
    for piece in tx {
        words.extend(piece);
    }
    Ok(words)
}

/// Resolves one unbroken speech clause across `{Ar, En, Fr}` in parallel when needed.
fn resolve_clause_trilingual(
    store: &Arc<ModelStore>,
    pcm: &[f32],
    hint: Option<PackKey>,
    beam: usize,
) -> Result<(String, PackKey, f32), String> {
    if pcm.len() < 1600 {
        return Ok((String::new(), PackKey::Ar, 0.0));
    }
    let (global, windows) = scan_clause_windows(store, pcm);
    let candidates = select_candidate_packs(global, &windows, hint);
    let (primary, conf) = global.primary();

    if candidates.len() == 1 {
        let m = store.get_pack(candidates[0])?;
        let desired = lang_code_for_pack(candidates[0], &store.cfg.ar_default);
        let eff = store.pick_effective_lang(&m, &desired);
        let words = decode_words(&m, &eff, pcm, beam)?;
        return Ok((join_words(&words), candidates[0], conf));
    }

    // Parallel decode across candidate language packs (all 3 fit warmly in RAM via max_loaded_packs=3).
    let pcm_slice = if pcm.len() > MAX_CLAUSE_SAMPLES_HARD {
        &pcm[..MAX_CLAUSE_SAMPLES_HARD]
    } else {
        pcm
    };
    let mut loaded: Vec<(PackKey, Arc<Models>, String)> = Vec::with_capacity(candidates.len());
    for &p in &candidates {
        if let Ok(m) = store.get_pack(p) {
            let desired = lang_code_for_pack(p, &store.cfg.ar_default);
            let eff = store.pick_effective_lang(&m, &desired);
            loaded.push((p, m, eff));
        }
    }
    if loaded.is_empty() {
        return Err("No ASR models could be loaded.".into());
    }

    let decoded: Vec<(PackKey, Result<Vec<Word>, String>)> = thread::scope(|scope| {
        let mut handles = Vec::with_capacity(loaded.len());
        for (pack, m_arc, eff) in &loaded {
            let m_clone = Arc::clone(m_arc);
            let eff_str = eff.as_str();
            let p_val = *pack;
            handles.push(scope.spawn(move || (p_val, decode_words(&m_clone, eff_str, pcm_slice, beam))));
        }
        handles.into_iter().filter_map(|h| h.join().ok()).collect()
    });

    let mut streams: HashMap<PackKey, Vec<Word>> = HashMap::new();
    for (p, res) in decoded {
        if let Ok(ws) = res {
            streams.insert(p, ws);
        }
    }
    let (merged, chosen_pack) = merge_trilingual_words(&streams, &windows, global, primary);
    let txt = join_words(&merged);
    if !txt.trim().is_empty() {
        return Ok((txt, chosen_pack, conf.max(0.75)));
    }
    // Safe fallback if merged returned empty
    for p in &candidates {
        if let Some(ws) = streams.get(p) {
            let fallback = join_words(ws);
            if !fallback.is_empty() {
                return Ok((fallback, *p, conf));
            }
        }
    }
    Ok((String::new(), primary, conf))
}

#[derive(Clone, Debug)]
struct AudioClause {
    pcm: Vec<f32>,
    gap_after_ms: u32,
}

/// Segments full mono 16 kHz audio into clean pause-bounded speech clauses (`<= 7.5 s` each)
/// using Silero VAD, so long multilingual recordings split cleanly at natural phrase boundaries.
fn segment_speech_clauses(store: &ModelStore, pcm: &[f32]) -> Vec<AudioClause> {
    if pcm.len() < 1600 {
        return Vec::new();
    }
    let Ok(vad) = store.get_vad() else {
        return vec![AudioClause { pcm: pcm.to_vec(), gap_after_ms: LONG_PAUSE_CLOSE_MS }];
    };
    let mut vst = VadState::new();
    let n_frames = pcm.len() / VAD_CHUNK;
    let mut voiced_flags = Vec::with_capacity(n_frames);
    let mut in_speech = false;
    for f in 0..n_frames {
        let p = vad.chunk(&mut vst, &pcm[f * VAD_CHUNK..(f + 1) * VAD_CHUNK]);
        in_speech = p > VAD_ON_PROB || (in_speech && p > VAD_OFF_PROB);
        voiced_flags.push(in_speech);
    }

    // Group active frames into ranges split on gaps >= CLAUSE_PAUSE_FRAMES or max span MAX_CLAUSE_SAMPLES.
    let mut raw_ranges: Vec<(usize, usize, u32)> = Vec::new(); // (start_samp, end_samp, gap_after_ms)
    let mut start_f: Option<usize> = None;
    let mut last_voiced_f: usize = 0;
    let mut voiced_count: usize = 0;
    let mut quiet_streak: usize = 0;

    for (f, &v) in voiced_flags.iter().enumerate() {
        if v {
            if start_f.is_none() {
                start_f = Some(f);
                voiced_count = 0;
            }
            voiced_count += 1;
            last_voiced_f = f;
            quiet_streak = 0;
            if let Some(sf) = start_f {
                if (f - sf) * VAD_CHUNK >= MAX_CLAUSE_SAMPLES {
                    // Find best quiet/low-energy valley in [sf + 5.0s .. f]
                    let lo = sf * VAD_CHUNK + LONG_VALLEY_SEARCH_START;
                    let hi = f * VAD_CHUNK;
                    let split = find_min_energy_cut(pcm, lo.min(hi), hi);
                    raw_ranges.push((sf * VAD_CHUNK, split, 200));
                    let next_f = (split / VAD_CHUNK).min(f);
                    start_f = Some(next_f);
                    voiced_count = f.saturating_sub(next_f);
                }
            }
        } else if start_f.is_some() {
            quiet_streak += 1;
            if quiet_streak >= CLAUSE_PAUSE_FRAMES && voiced_count >= MIN_CLAUSE_SPEECH_FRAMES {
                let sf = start_f.unwrap();
                raw_ranges.push((sf * VAD_CHUNK, (last_voiced_f + 1) * VAD_CHUNK, (quiet_streak as u32) * 32));
                start_f = None;
                voiced_count = 0;
                quiet_streak = 0;
            }
        }
    }
    if let Some(sf) = start_f {
        if voiced_count >= 4 {
            raw_ranges.push((sf * VAD_CHUNK, ((last_voiced_f + 1) * VAD_CHUNK).min(pcm.len()), LONG_PAUSE_CLOSE_MS));
        }
    }

    if raw_ranges.is_empty() {
        let rms_sq = pcm.iter().map(|s| s * s).sum::<f32>() / (pcm.len().max(1) as f32);
        if rms_sq > 0.00003 {
            return vec![AudioClause { pcm: pcm.to_vec(), gap_after_ms: LONG_PAUSE_CLOSE_MS }];
        }
        return Vec::new();
    }

    // Update exact inter-clause silence gap in ms for natural punctuation joining.
    for i in 0..raw_ranges.len().saturating_sub(1) {
        let gap_samples = raw_ranges[i + 1].0.saturating_sub(raw_ranges[i].1);
        raw_ranges[i].2 = ((gap_samples * 1000) / SR) as u32;
    }
    if let Some(last) = raw_ranges.last_mut() {
        last.2 = LONG_PAUSE_CLOSE_MS;
    }

    // Pad edges safely without overlapping neighboring clauses.
    let mut clauses = Vec::with_capacity(raw_ranges.len());
    for (idx, &(s, e, gap_ms)) in raw_ranges.iter().enumerate() {
        let min_s = if idx == 0 {
            0
        } else {
            (raw_ranges[idx - 1].1 + s) / 2
        };
        let max_e = if idx + 1 >= raw_ranges.len() {
            pcm.len()
        } else {
            (e + raw_ranges[idx + 1].0) / 2
        };
        let ps = s.saturating_sub(CLAUSE_PAD_SAMPLES).max(min_s);
        let pe = (e + CLAUSE_PAD_SAMPLES).min(max_e).min(pcm.len());
        if pe > ps + 1600 {
            clauses.push(AudioClause {
                pcm: pcm[ps..pe].to_vec(),
                gap_after_ms: gap_ms,
            });
        }
    }
    clauses
}

/// Finds the lowest RMS-energy cut index (aligned cleanly) inside `[lo, hi]`.
fn find_min_energy_cut(pcm: &[f32], lo: usize, hi: usize) -> usize {
    if hi <= lo + 400 || hi > pcm.len() {
        return lo.min(pcm.len());
    }
    let win = 400; // 25 ms
    let step = 160; // 10 ms
    let mut best_pos = (lo + hi) / 2;
    let mut best_e = f32::INFINITY;
    let mut p = lo;
    while p + win <= hi {
        let e = pcm[p..p + win].iter().map(|s| s * s).sum::<f32>();
        if e < best_e {
            best_e = e;
            best_pos = p + win / 2;
        }
        p += step;
    }
    best_pos
}

/// Batch / offline tri-lingual transcription used by `/transcribe` (WhatsApp/Telegram voice notes).
fn transcribe_auto_trilingual(
    store: &Arc<ModelStore>,
    pcm: &[f32],
    beam: usize,
) -> Result<(String, String, f32), String> {
    let clauses = segment_speech_clauses(store, pcm);
    if clauses.is_empty() {
        return Ok((String::new(), store.cfg.ar_default.clone(), 0.0));
    }
    if clauses.len() == 1 {
        let (txt, pack, conf) = resolve_clause_trilingual(store, &clauses[0].pcm, None, beam)?;
        return Ok((txt, lang_code_for_pack(pack, &store.cfg.ar_default), conf));
    }

    // Parallelize clause resolution (bounded neatly across clauses so multi-sentence notes finish fast!)
    let mut resolved: Vec<(String, PackKey, f32, bool)> = Vec::with_capacity(clauses.len());
    let mut prev_pack: Option<PackKey> = None;
    for cl in &clauses {
        let (txt, pack, conf) = resolve_clause_trilingual(store, &cl.pcm, prev_pack, beam)?;
        if !txt.trim().is_empty() {
            prev_pack = Some(pack);
            resolved.push((txt, pack, conf, cl.gap_after_ms >= LONG_PAUSE_CLOSE_MS));
        }
    }
    let pairs: Vec<(String, bool)> = resolved.iter().map(|(t, _, _, k)| (t.clone(), *k)).collect();
    let final_text = join_clauses(&pairs);
    let dominant_pack = resolved
        .iter()
        .max_by(|a, b| a.2.total_cmp(&b.2))
        .map(|(_, p, _, _)| *p)
        .unwrap_or(PackKey::Ar);
    let avg_conf = if resolved.is_empty() {
        0.0
    } else {
        resolved.iter().map(|(_, _, c, _)| *c).sum::<f32>() / (resolved.len() as f32)
    };
    Ok((final_text, lang_code_for_pack(dominant_pack, &store.cfg.ar_default), avg_conf))
}

fn push_bounded(buf: &mut Vec<f32>, chunk: &[f32], cap: usize) {
    if buf.len() >= cap {
        return;
    }
    let take = (cap - buf.len()).min(chunk.len());
    buf.extend_from_slice(&chunk[..take]);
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
        if matches!(req_lang, RequestedLang::Auto) {
            store.warm_core();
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

fn compose_live_display(committed_clauses: &[(String, bool)], open_text: &str) -> (String, String) {
    let prefix = join_clauses(committed_clauses);
    let combined = combine_text(&prefix, open_text);
    (prefix, combined)
}

/// Tracks incremental VAD frames over the current open clause to trigger ultra-fast onset,
/// clean pause-boundary commits, and mid-breath language switches.
struct LiveClauseTracker {
    vad: Option<Arc<Vad>>,
    vst: VadState,
    vad_pos: usize,
    in_speech: bool,
    voiced_samples: usize,
    quiet_frames: usize,
    had_speech: bool,
    last_redetect_voiced: usize,
}

impl LiveClauseTracker {
    fn new(store: &ModelStore) -> Self {
        Self {
            vad: store.get_vad().ok(),
            vst: VadState::new(),
            vad_pos: 0,
            in_speech: false,
            voiced_samples: 0,
            quiet_frames: 0,
            had_speech: false,
            last_redetect_voiced: 0,
        }
    }

    fn reset_clause(&mut self) {
        self.vst = VadState::new();
        self.vad_pos = 0;
        self.in_speech = false;
        self.voiced_samples = 0;
        self.quiet_frames = 0;
        self.had_speech = false;
        self.last_redetect_voiced = 0;
    }

    /// Consumes newly appended samples up to `clause_pcm.len()` and reports:
    /// `(clause_closed_at_pause_ms)` if a clean pause split occurred.
    fn advance(&mut self, clause_pcm: &[f32]) -> Option<u32> {
        let Some(ref vad) = self.vad else {
            // Fallback energy heuristic if Silero VAD is unavailable in stubbed tests.
            while self.vad_pos + VAD_CHUNK <= clause_pcm.len() {
                let frame = &clause_pcm[self.vad_pos..self.vad_pos + VAD_CHUNK];
                let e = frame.iter().map(|s| s * s).sum::<f32>() / (VAD_CHUNK as f32);
                self.vad_pos += VAD_CHUNK;
                if e > 0.0002 {
                    self.had_speech = true;
                    self.voiced_samples += VAD_CHUNK;
                    self.quiet_frames = 0;
                } else if self.had_speech {
                    self.quiet_frames += 1;
                    if self.quiet_frames >= CLAUSE_PAUSE_FRAMES
                        && self.voiced_samples >= MIN_CLAUSE_SPEECH_FRAMES * VAD_CHUNK
                    {
                        return Some((self.quiet_frames as u32) * 32);
                    }
                }
            }
            return None;
        };

        while self.vad_pos + VAD_CHUNK <= clause_pcm.len() {
            let p = vad.chunk(&mut self.vst, &clause_pcm[self.vad_pos..self.vad_pos + VAD_CHUNK]);
            self.vad_pos += VAD_CHUNK;
            self.in_speech = p > VAD_ON_PROB || (self.in_speech && p > VAD_OFF_PROB);
            if self.in_speech {
                self.had_speech = true;
                self.voiced_samples += VAD_CHUNK;
                self.quiet_frames = 0;
            } else if self.had_speech {
                self.quiet_frames += 1;
                if self.quiet_frames >= CLAUSE_PAUSE_FRAMES
                    && self.voiced_samples >= MIN_CLAUSE_SPEECH_FRAMES * VAD_CHUNK
                {
                    return Some((self.quiet_frames as u32) * 32);
                }
            }
        }
        None
    }
}

/// Real-time streaming worker supporting Fixed language mode OR simultaneous Auto tri-lingual
/// mode (`ar` + `en` + `fr`) with dynamic pause-segmented & mid-clause language switching.
fn run_stream_worker(store: Arc<ModelStore>, req_lang: RequestedLang, rx: Receiver<StreamCmd>) {
    let init_fixed = |store: &ModelStore, pack: PackKey, code: &str| -> Result<(Arc<Models>, String), String> {
        let m = store.get_pack(pack)?;
        let effective = store.pick_effective_lang(&m, code);
        Ok((m, effective))
    };

    if let RequestedLang::Fixed { pack, code } = req_lang {
        run_fixed_stream_worker(&store, &init_fixed, pack, &code, &rx);
        return;
    }

    let mut committed_clauses: Vec<(String, bool)> = Vec::new();
    let mut clause_pcm: Vec<f32> = Vec::new();
    let mut tracker = LiveClauseTracker::new(&store);
    let mut last_pack_hint: Option<PackKey> = None;

    let mut active_pack: Option<PackKey> = None;
    let mut active_lang = String::new();
    let mut active_models: Option<Arc<Models>> = None;
    let mut active_conf: f32 = 0.0;
    let mut committed_words: Vec<Word> = Vec::new();
    let mut partial_words: Vec<Word> = Vec::new();
    let mut streamed_samples: usize = 0;

    'outer: loop {
        // Phase A: Detect opening language of the current open clause (~0.9s voiced speech).
        let (pack, lang_code, m_arc, open_conf) = loop {
            if let Some(p) = active_pack.take() {
                if let Some(m) = active_models.take() {
                    break (p, active_lang.clone(), m, active_conf);
                }
            }
            let Ok(cmd) = rx.recv_timeout(STREAM_IDLE_TIMEOUT) else {
                return;
            };
            match cmd {
                StreamCmd::Cancel => return,
                StreamCmd::Chunk(pcm, rtx) => {
                    if !pcm.is_empty() {
                        push_bounded(&mut clause_pcm, &pcm, MAX_CLAUSE_SAMPLES_HARD);
                    }
                    let pause_ms = tracker.advance(&clause_pcm);
                    // Wait until clause hits 0.9s voiced OR 1.8s wall buffer with speech energy OR a short pause closed a short utterance.
                    let energy = clause_pcm.iter().map(|s| s * s).sum::<f32>() / (clause_pcm.len().max(1) as f32);
                    let closed_short = pause_ms.is_some() && tracker.voiced_samples >= SR / 4;
                    let ready = tracker.voiced_samples >= INITIAL_LID_VOICED_SAMPLES
                        || (clause_pcm.len() >= MAX_INITIAL_WAIT_SAMPLES && (tracker.had_speech || energy > 0.0001))
                        || closed_short;
                    if !ready {
                        let (pfx, live) = compose_live_display(&committed_clauses, "");
                        let _ = rtx.send(StreamReply {
                            committed: pfx,
                            partial: String::new(),
                            text: live,
                            language: last_pack_hint
                                .map(|p| lang_code_for_pack(p, &store.cfg.ar_default))
                                .unwrap_or_else(|| "detecting".into()),
                            confidence: 0.0,
                            error: None,
                        });
                        continue;
                    }

                    // If pause already ended this short clause (e.g., quick standalone foreign phrase), resolve immediately!
                    if let Some(gap_ms) = pause_ms {
                        let cut = clause_pcm.len().saturating_sub(((gap_ms as usize / 32) / 2) * VAD_CHUNK);
                        if cut > 1600 {
                            if let Ok((txt, p, conf)) = resolve_clause_trilingual(&store, &clause_pcm[..cut], last_pack_hint, store.cfg.default_beam) {
                                if !txt.trim().is_empty() {
                                    committed_clauses.push((txt, gap_ms >= LONG_PAUSE_CLOSE_MS));
                                    last_pack_hint = Some(p);
                                    active_conf = conf;
                                }
                            }
                            let tail = clause_pcm[cut..].to_vec();
                            clause_pcm = tail;
                            tracker.reset_clause();
                            let (pfx, live) = compose_live_display(&committed_clauses, "");
                            let _ = rtx.send(StreamReply {
                                committed: pfx,
                                partial: String::new(),
                                text: live,
                                language: last_pack_hint
                                    .map(|p| lang_code_for_pack(p, &store.cfg.ar_default))
                                    .unwrap_or_else(|| store.cfg.ar_default.clone()),
                                confidence: active_conf,
                                error: None,
                            });
                            continue;
                        }
                    }

                    let (cand_pack, _cand_lang, prob) = store.detect_lang(&clause_pcm);
                    let chosen_pack = if prob < 0.45 && last_pack_hint.is_some() && energy < 0.0001 {
                        last_pack_hint.unwrap()
                    } else {
                        cand_pack
                    };
                    let chosen_lang = lang_code_for_pack(chosen_pack, &store.cfg.ar_default);
                    match init_fixed(&store, chosen_pack, &chosen_lang) {
                        Ok((m, eff)) => {
                            last_pack_hint = Some(chosen_pack);
                            let mut sess = match Session::new(&m, &eff, Options { beam: 2, low_cpu: true, ..Options::default() }) {
                                Ok(s) => s,
                                Err(e) => {
                                    let _ = rtx.send(StreamReply {
                                        committed: join_clauses(&committed_clauses),
                                        partial: String::new(),
                                        text: join_clauses(&committed_clauses),
                                        language: eff,
                                        confidence: 0.0,
                                        error: Some(e),
                                    });
                                    return;
                                }
                            };
                            committed_words.clear();
                            partial_words.clear();
                            let evs = sess.push(&clause_pcm);
                            apply_events(evs, &mut committed_words, &mut partial_words);
                            streamed_samples = clause_pcm.len();
                            let open_txt = combine_text(&join_words(&committed_words), &join_words(&partial_words));
                            let (pfx, live) = compose_live_display(&committed_clauses, &open_txt);
                            let _ = rtx.send(StreamReply {
                                committed: pfx,
                                partial: join_words(&partial_words),
                                text: live,
                                language: eff.clone(),
                                confidence: prob,
                                error: None,
                            });
                            drop(sess);
                            break (chosen_pack, eff, m, prob);
                        }
                        Err(e) => {
                            let _ = rtx.send(StreamReply {
                                committed: join_clauses(&committed_clauses),
                                partial: String::new(),
                                text: join_clauses(&committed_clauses),
                                language: String::new(),
                                confidence: 0.0,
                                error: Some(e),
                            });
                            return;
                        }
                    }
                }
                StreamCmd::Finish(rtx) => {
                    if !clause_pcm.is_empty() {
                        match transcribe_auto_trilingual(&store, &clause_pcm, store.cfg.default_beam) {
                            Ok((txt, lang, conf)) => {
                                if !txt.trim().is_empty() {
                                    committed_clauses.push((txt, true));
                                }
                                let final_text = join_clauses(&committed_clauses);
                                let _ = rtx.send(StreamReply {
                                    committed: final_text.clone(),
                                    partial: String::new(),
                                    text: final_text,
                                    language: lang,
                                    confidence: conf,
                                    error: None,
                                });
                            }
                            Err(e) => {
                                let final_text = join_clauses(&committed_clauses);
                                let _ = rtx.send(StreamReply {
                                    committed: final_text.clone(),
                                    partial: String::new(),
                                    text: final_text,
                                    language: store.cfg.ar_default.clone(),
                                    confidence: 0.0,
                                    error: Some(e),
                                });
                            }
                        }
                    } else {
                        let final_text = join_clauses(&committed_clauses);
                        let _ = rtx.send(StreamReply {
                            committed: final_text.clone(),
                            partial: String::new(),
                            text: final_text,
                            language: last_pack_hint
                                .map(|p| lang_code_for_pack(p, &store.cfg.ar_default))
                                .unwrap_or_else(|| store.cfg.ar_default.clone()),
                            confidence: active_conf,
                            error: None,
                        });
                    }
                    return;
                }
            }
        };

        // Phase B: Stream live words inside the open clause with pause splitting & mid-breath switch detection.
        let mut sess = match Session::new(&m_arc, &lang_code, Options { beam: 2, low_cpu: true, ..Options::default() }) {
            Ok(s) => s,
            Err(_) => return,
        };
        if streamed_samples > 0 && streamed_samples <= clause_pcm.len() {
            committed_words.clear();
            partial_words.clear();
            let evs = sess.push(&clause_pcm);
            apply_events(evs, &mut committed_words, &mut partial_words);
        }

        let cur_pack = pack;
        let cur_lang = lang_code;
        let cur_conf = open_conf;

        loop {
            let Ok(cmd) = rx.recv_timeout(STREAM_IDLE_TIMEOUT) else {
                return;
            };
            match cmd {
                StreamCmd::Cancel => return,
                StreamCmd::Chunk(pcm, rtx) => {
                    let prev_len = clause_pcm.len();
                    if !pcm.is_empty() {
                        push_bounded(&mut clause_pcm, &pcm, MAX_CLAUSE_SAMPLES_HARD);
                    }
                    let new_slice = if clause_pcm.len() > prev_len {
                        &clause_pcm[prev_len..]
                    } else {
                        &[]
                    };
                    if !new_slice.is_empty() {
                        let evs = sess.push(new_slice);
                        apply_events(evs, &mut committed_words, &mut partial_words);
                    }
                    let pause_ms = tracker.advance(&clause_pcm);

                    // 1) Pause boundary OR long unbroken clause boundary: finalize closed clause with tri-lingual resolution!
                    let hit_max_len = clause_pcm.len() >= MAX_CLAUSE_SAMPLES;
                    if pause_ms.is_some() || hit_max_len {
                        drop(sess);
                        let (cut, gap_ms) = if let Some(gms) = pause_ms {
                            let c = clause_pcm.len().saturating_sub(((gms as usize / 32) / 2) * VAD_CHUNK);
                            (c.max(1600).min(clause_pcm.len()), gms)
                        } else {
                            let lo = LONG_VALLEY_SEARCH_START.min(clause_pcm.len());
                            (find_min_energy_cut(&clause_pcm, lo, clause_pcm.len()), 200)
                        };
                        if let Ok((txt, resolved_pack, _)) = resolve_clause_trilingual(&store, &clause_pcm[..cut], Some(cur_pack), store.cfg.default_beam) {
                            if !txt.trim().is_empty() {
                                committed_clauses.push((txt, gap_ms >= LONG_PAUSE_CLOSE_MS));
                                last_pack_hint = Some(resolved_pack);
                            }
                        }
                        let tail = clause_pcm[cut..].to_vec();
                        clause_pcm = tail;
                        tracker.reset_clause();
                        committed_words.clear();
                        partial_words.clear();
                        let _ = tracker.advance(&clause_pcm);
                        let (pfx, live) = compose_live_display(&committed_clauses, "");
                        let _ = rtx.send(StreamReply {
                            committed: pfx,
                            partial: String::new(),
                            text: live,
                            language: cur_lang.clone(),
                            confidence: cur_conf,
                            error: None,
                        });
                        continue 'outer;
                    }

                    // 2) Rolling mid-breath check every ~1.0s of voiced speech (fixes both early mis-LID and mid-sentence switching).
                    if tracker.voiced_samples >= tracker.last_redetect_voiced + MID_CLAUSE_REDETECT_VOICED_STEP {
                        tracker.last_redetect_voiced = tracker.voiced_samples;
                        let tail_start = clause_pcm.len().saturating_sub((SR * 13) / 10);
                        if let Some(tail_sc) = store.score_lid_window(&clause_pcm[tail_start..], true) {
                            let (tail_pack, tail_prob) = tail_sc.primary();
                            if tail_pack != cur_pack && tail_prob >= 0.72 {
                                let head_sc = if tail_start >= SR {
                                    store.score_lid_window(&clause_pcm[..tail_start], true)
                                } else {
                                    None
                                };
                                let head_is_cur = head_sc.is_some_and(|hs| hs.score_of(cur_pack) >= 0.56);
                                drop(sess);
                                if head_is_cur {
                                    // Speaker genuinely shifted language mid-sentence! Commit head in cur_pack, continue tail in tail_pack!
                                    let cut = find_min_energy_cut(&clause_pcm, tail_start.saturating_sub(SR / 3), tail_start + (SR / 5).min(clause_pcm.len() - tail_start));
                                    if let Ok((txt, rp, _)) = resolve_clause_trilingual(&store, &clause_pcm[..cut], Some(cur_pack), store.cfg.default_beam) {
                                        if !txt.trim().is_empty() {
                                            committed_clauses.push((txt, false));
                                            last_pack_hint = Some(rp);
                                        }
                                    }
                                    clause_pcm = clause_pcm[cut..].to_vec();
                                    tracker.reset_clause();
                                    let _ = tracker.advance(&clause_pcm);
                                }
                                // Switch active pack to tail_pack seamlessly
                                let next_lang = lang_code_for_pack(tail_pack, &store.cfg.ar_default);
                                if let Ok((nm, neff)) = init_fixed(&store, tail_pack, &next_lang) {
                                    active_pack = Some(tail_pack);
                                    active_lang = neff.clone();
                                    active_models = Some(nm);
                                    active_conf = tail_prob;
                                    last_pack_hint = Some(tail_pack);
                                    let (pfx, live) = compose_live_display(&committed_clauses, "");
                                    let _ = rtx.send(StreamReply {
                                        committed: pfx,
                                        partial: String::new(),
                                        text: live,
                                        language: neff,
                                        confidence: tail_prob,
                                        error: None,
                                    });
                                    continue 'outer;
                                }
                                // Restore current session if pack load failed
                                break;
                            }
                        }
                    }

                    let open_txt = combine_text(&join_words(&committed_words), &join_words(&partial_words));
                    let (pfx, live) = compose_live_display(&committed_clauses, &open_txt);
                    let _ = rtx.send(StreamReply {
                        committed: pfx,
                        partial: join_words(&partial_words),
                        text: live,
                        language: cur_lang.clone(),
                        confidence: cur_conf,
                        error: None,
                    });
                }
                StreamCmd::Finish(rtx) => {
                    // Finish remaining tail clause using fast tri-lingual resolution
                    let live_evs = sess.finish();
                    apply_events(live_evs, &mut committed_words, &mut partial_words);
                    let live_open = join_words(&committed_words);
                    drop(sess);

                    let mut final_open = live_open;
                    let mut out_lang = cur_lang.clone();
                    let mut out_conf = cur_conf;

                    if clause_pcm.len() >= 1600 && clause_pcm.len() <= MAX_CLAUSE_SAMPLES_HARD {
                        let clauses = segment_speech_clauses(&store, &clause_pcm);
                        if clauses.len() > 1 {
                            for cl in &clauses {
                                if let Ok((t, p, c)) = resolve_clause_trilingual(&store, &cl.pcm, Some(cur_pack), store.cfg.default_beam) {
                                    if !t.trim().is_empty() {
                                        committed_clauses.push((t, cl.gap_after_ms >= LONG_PAUSE_CLOSE_MS));
                                        out_lang = lang_code_for_pack(p, &store.cfg.ar_default);
                                        out_conf = c;
                                    }
                                }
                            }
                            final_open.clear();
                        } else if clause_pcm.len() <= FINAL_REFINE_MAX_SAMPLES || clause_pcm.len() >= SR {
                            if let Ok((t, p, c)) = resolve_clause_trilingual(&store, &clause_pcm, Some(cur_pack), store.cfg.default_beam) {
                                if !t.trim().is_empty() {
                                    final_open = t;
                                    out_lang = lang_code_for_pack(p, &store.cfg.ar_default);
                                    out_conf = c;
                                }
                            }
                        }
                    }

                    if !final_open.trim().is_empty() {
                        committed_clauses.push((final_open, true));
                    }
                    let final_text = join_clauses(&committed_clauses);
                    let _ = rtx.send(StreamReply {
                        committed: final_text.clone(),
                        partial: String::new(),
                        text: final_text,
                        language: out_lang,
                        confidence: out_conf,
                        error: None,
                    });
                    return;
                }
            }
        }
    }
}

fn run_fixed_stream_worker(
    store: &Arc<ModelStore>,
    init_fixed: &dyn Fn(&ModelStore, PackKey, &str) -> Result<(Arc<Models>, String), String>,
    pack: PackKey,
    code: &str,
    rx: &Receiver<StreamCmd>,
) {
    let (m_arc, active_lang) = match init_fixed(store, pack, code) {
        Ok(v) => v,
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
    };

    let Ok(mut sess) = Session::new(&m_arc, &active_lang, Options { beam: 2, low_cpu: true, ..Options::default() }) else {
        return;
    };
    let mut committed_words: Vec<Word> = Vec::new();
    let mut partial_words: Vec<Word> = Vec::new();
    loop {
        let Ok(cmd) = rx.recv_timeout(STREAM_IDLE_TIMEOUT) else {
            return;
        };
        match cmd {
            StreamCmd::Cancel => return,
            StreamCmd::Chunk(pcm, rtx) => {
                if !pcm.is_empty() {
                    let evs = sess.push(&pcm);
                    apply_events(evs, &mut committed_words, &mut partial_words);
                }
                let committed = join_words(&committed_words);
                let partial = join_words(&partial_words);
                let text = combine_text(&committed, &partial);
                let _ = rtx.send(StreamReply {
                    committed,
                    partial,
                    text,
                    language: active_lang.clone(),
                    confidence: 1.0,
                    error: None,
                });
            }
            StreamCmd::Finish(rtx) => {
                let evs = sess.finish();
                apply_events(evs, &mut committed_words, &mut partial_words);
                let text = join_words(&committed_words);
                let _ = rtx.send(StreamReply {
                    committed: text.clone(),
                    partial: String::new(),
                    text,
                    language: active_lang.clone(),
                    confidence: 1.0,
                    error: None,
                });
                return;
            }
        }
    }
}

fn transcribe_pcm(models: &Models, lang: &str, pcm: &[f32], beam: usize) -> Result<String, String> {
    let words = decode_words(models, lang, pcm, beam)?;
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
            let result = match req_lang {
                RequestedLang::Auto => transcribe_auto_trilingual(&store, &pcm, beam),
                RequestedLang::Fixed { pack, code } => {
                    let models = match store.get_pack(pack) {
                        Ok(m) => m,
                        Err(e) => {
                            write_err(&mut stream, 500, &e);
                            return;
                        }
                    };
                    let eff = store.pick_effective_lang(&models, &code);
                    transcribe_pcm(&models, &eff, &pcm, beam).map(|t| (t, eff, 1.0))
                }
            };
            match result {
                Ok((text, effective_lang, confidence)) => {
                    let elapsed_ms = t0.elapsed().as_millis();
                    let resp = format!(
                        "{{\"text\":{},\"language\":{},\"confidence\":{confidence:.3},\"duration_s\":{duration_s:.2},\"elapsed_ms\":{elapsed_ms},\"provider\":\"tinyasr\",\"model\":\"tinyasr-int4\"}}",
                        json_escape(&text),
                        json_escape(&effective_lang)
                    );
                    write_json(&mut stream, 200, &resp);
                }
                Err(e) => write_err(&mut stream, 500, &e),
            }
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

    fn w(text: &str, start: f32, end: f32) -> Word {
        Word { text: text.into(), start, end, join: false }
    }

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
            w("أهلاً", 0.0, 0.3),
            w("بيك", 0.3, 0.6),
            Word { text: "\n\n".into(), start: 0.6, end: 0.6, join: true },
            w("Hello", 0.7, 1.0),
            Word { text: "!".into(), start: 1.0, end: 1.1, join: true },
        ];
        assert_eq!(join_words(&ws), "أهلاً بيك\n\nHello!");
    }

    #[test]
    fn joins_clauses_preserving_long_pause_stops_and_cleaning_short_breaks() {
        let joined = join_clauses(&[
            ("عاوز أعمل إيجنت.".into(), false),
            ("customer support.".into(), false),
            ("avec une réponse rapide.".into(), true),
        ]);
        assert_eq!(
            joined,
            "عاوز أعمل إيجنت customer support avec une réponse rapide."
        );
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

    #[test]
    fn cross_script_phonetic_skeleton_matches_borrowed_en_fr_terms() {
        assert!(skeleton_match(&ar_phonetic_skeleton("ايجنت"), &latin_phonetic_skeleton("agent")) >= 0.99);
        assert!(skeleton_match(&ar_phonetic_skeleton("تريدينج"), &latin_phonetic_skeleton("trading")) >= 0.78);
        assert!(skeleton_match(&ar_phonetic_skeleton("داشبورد"), &latin_phonetic_skeleton("dashboard")) >= 0.99);
        assert!(skeleton_match(&ar_phonetic_skeleton("بونجور"), &latin_phonetic_skeleton("bonjour")) >= 0.99);
        assert!(skeleton_match(&ar_phonetic_skeleton("ميرسي"), &latin_phonetic_skeleton("merci")) >= 0.99);
        // Core Egyptian Arabic words are protected from cross-script overwrite.
        assert!(is_core_arabic_word("عاوز"));
        assert!(is_core_arabic_word("أعمل"));
        assert!(is_core_arabic_word("العملاء"));
    }

    #[test]
    fn candidate_pack_selection_triggers_parallel_on_mixed_windows_and_stays_single_when_pure() {
        let pure_ar = LidScores { ar: 0.96, en: 0.02, fr: 0.02, bin_en: 0.50, bin_fr: 0.50 };
        let pure_wins = vec![
            TidWindow { start_s: 0.0, end_s: 1.2, scores: pure_ar },
            TidWindow { start_s: 0.6, end_s: 1.8, scores: pure_ar },
        ];
        assert_eq!(select_candidate_packs(pure_ar, &pure_wins, None), vec![PackKey::Ar]);

        let mixed_wins = vec![
            TidWindow { start_s: 0.0, end_s: 1.2, scores: LidScores { ar: 0.88, en: 0.08, fr: 0.04, bin_en: 0.66, bin_fr: 0.34 } },
            TidWindow { start_s: 0.6, end_s: 1.8, scores: LidScores { ar: 0.32, en: 0.58, fr: 0.10, bin_en: 0.85, bin_fr: 0.15 } },
            TidWindow { start_s: 1.2, end_s: 2.5, scores: LidScores { ar: 0.25, en: 0.18, fr: 0.57, bin_en: 0.24, bin_fr: 0.76 } },
        ];
        let mixed_cands = select_candidate_packs(
            LidScores { ar: 0.52, en: 0.28, fr: 0.20, bin_en: 0.58, bin_fr: 0.42 },
            &mixed_wins,
            None,
        );
        assert!(mixed_cands.contains(&PackKey::Ar));
        assert!(mixed_cands.contains(&PackKey::En));
        assert!(mixed_cands.contains(&PackKey::Fr));
    }

    #[test]
    fn merge_trilingual_words_fuses_ar_en_fr_without_duplication_or_garbling() {
        let mut streams = HashMap::new();
        streams.insert(
            PackKey::Ar,
            vec![
                w("عاوز", 0.04, 0.42),
                w("أعمل", 0.44, 0.80),
                w("ايجنت", 0.84, 1.32),
                w("جديد", 1.36, 1.72),
                w("ميرسي.", 1.78, 2.25),
            ],
        );
        streams.insert(
            PackKey::En,
            vec![
                w("was", 0.04, 0.42),
                w("am", 0.44, 0.80),
                w("agent", 0.84, 1.32),
                w("uh", 1.36, 1.72),
                w("mercy", 1.78, 2.25),
            ],
        );
        streams.insert(
            PackKey::Fr,
            vec![
                w("oser", 0.04, 0.42),
                w("elle", 0.44, 0.80),
                w("gent", 0.84, 1.32),
                w("dit", 1.36, 1.72),
                w("merci.", 1.78, 2.25),
            ],
        );
        let windows = vec![
            TidWindow { start_s: 0.0, end_s: 0.85, scores: LidScores { ar: 0.90, en: 0.06, fr: 0.04, bin_en: 0.60, bin_fr: 0.40 } },
            TidWindow { start_s: 0.70, end_s: 1.50, scores: LidScores { ar: 0.25, en: 0.66, fr: 0.09, bin_en: 0.88, bin_fr: 0.12 } },
            TidWindow { start_s: 1.30, end_s: 2.30, scores: LidScores { ar: 0.42, en: 0.12, fr: 0.46, bin_en: 0.20, bin_fr: 0.80 } },
        ];
        let global = LidScores { ar: 0.56, en: 0.26, fr: 0.18, bin_en: 0.59, bin_fr: 0.41 };
        let (merged, _) = merge_trilingual_words(&streams, &windows, global, PackKey::Ar);
        assert_eq!(join_words(&merged), "عاوز أعمل agent جديد merci.");
    }
}
