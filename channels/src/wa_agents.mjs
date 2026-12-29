/**
 * Routing WhatsApp chats to agents on the shared number.
 * A chat picks an agent by sending its code ("#" + 8 hex chars, prefilled by the agent's wa.me link)
 * or, for people allowed to use Agent Father, "@AgentName". The chat then stays on that agent until
 * it sends "exit". Pure helpers are exported for unit tests; the store persists the chat → agent map.
 */
import { existsSync, readFileSync, writeFileSync, renameSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';

const CODE_RE = /(?:^|\s)#([0-9a-f]{8})(?=$|[\s.,!?)])/i;
const EXIT_RE = /^\s*[#/]?(exit|quit|leave|stop agent|quitter|sortir)\s*[.!]?\s*$/i;
const MENTION_RE = /^@([^\n:,]{2,60}?)\s*(?:[:,\n]\s*([\s\S]*))?$/;
const AF_MENTION_RE = /^@(?:agent[\s_-]*father|father)\s*(?:[:,\n]\s*([\s\S]*))?$/i;
const AGENT_CMD_RE = /^\/(new|newchat|reset|help|status|whoami|agents|exit)\b\s*([\s\S]*)$/i;

/** Prefix of agent replies in multi-agent and self-chat threads (also used as an echo guard). */
export const AGENT_REPLY_PREFIX_RE = /^🤖 \*[^*\n]{1,60}\*\n/;

export function agentReplyPrefix(name) {
  return `🤖 *${String(name).replace(/[*\n]/g, '').slice(0, 60)}*\n`;
}

/** The agent code in a message ("Hi Nova! #1a2b3c4d" → "1a2b3c4d"), or null. */
export function parseAgentCode(text) {
  const m = CODE_RE.exec(String(text ?? ''));
  return m ? m[1].toLowerCase() : null;
}

/** The message without the agent code, trimmed ("Hi Nova! #1a2b3c4d" → "Hi Nova!"). */
export function stripAgentCode(text) {
  return String(text ?? '').replace(/(^|\s)#[0-9a-f]{8}(?=$|[\s.,!?)])/gi, '$1').replace(/\s{2,}/g, ' ').trim();
}

/** "@AgentFather: list agents" → { rest: "list agents" }; "@father" → { rest: "" }. */
export function parseAgentFatherMention(text) {
  const m = AF_MENTION_RE.exec(String(text ?? '').trim());
  if (!m) return null;
  return { rest: (m[1] ?? '').trim() };
}

/** "@Nova: hello" → { name: "Nova", rest: "hello" }; "@Nova" → { name: "Nova", rest: "" }. */
export function parseAgentMention(text) {
  const trimmed = String(text ?? '').trim();
  if (AF_MENTION_RE.test(trimmed)) return null;
  const m = MENTION_RE.exec(trimmed);
  if (!m) return null;
  return { name: m[1].trim(), rest: (m[2] ?? '').trim() };
}

/** Recognizes slash commands ("/new", "/reset", "/status", "/help", "/agents", "/exit"). */
export function parseAgentCommand(text) {
  const m = AGENT_CMD_RE.exec(String(text ?? '').trim());
  if (!m) return null;
  return { cmd: m[1].toLowerCase(), arg: (m[2] ?? '').trim() };
}

export function isExitText(text) {
  return EXIT_RE.test(String(text ?? ''));
}

/**
 * Per-(chatId, targetKey) concurrency scheduler for parallel multi-agent WhatsApp chats.
 * - Route resolution/switching steps for one chat run strictly in order (fast, no LLM wait).
 * - Actual agent/Agent Father turns run strictly FIFO within the same (chatId, targetKey) lane,
 *   while DIFFERENT targets (Agent A, Agent B, Agent Father) execute concurrently in parallel.
 */
export function createKeyedWorkQueue() {
  const routeQueues = new Map();
  const targetQueues = new Map();
  const activeByChat = new Map();

  function incActive(chatId) {
    activeByChat.set(chatId, (activeByChat.get(chatId) || 0) + 1);
  }

  function decActive(chatId) {
    const next = (activeByChat.get(chatId) || 1) - 1;
    if (next <= 0) activeByChat.delete(chatId);
    else activeByChat.set(chatId, next);
  }

  function enqueueRoute(chatId, fn) {
    const prev = routeQueues.get(chatId) || Promise.resolve();
    const next = prev.then(fn, fn).finally(() => {
      if (routeQueues.get(chatId) === next) {
        routeQueues.delete(chatId);
      }
    });
    routeQueues.set(chatId, next);
    return next;
  }

  function enqueueTarget(chatId, targetKey, fn) {
    const laneKey = `${chatId}::${targetKey}`;
    const prev = targetQueues.get(laneKey) || Promise.resolve();
    incActive(chatId);
    const wrapped = async () => {
      try {
        return await fn();
      } finally {
        decActive(chatId);
      }
    };
    const next = prev.then(wrapped, wrapped).finally(() => {
      if (targetQueues.get(laneKey) === next) {
        targetQueues.delete(laneKey);
      }
    });
    targetQueues.set(laneKey, next);
    return next;
  }

  function activeCount(chatId = null) {
    if (chatId !== null) return activeByChat.get(chatId) || 0;
    let sum = 0;
    for (const v of activeByChat.values()) sum += v;
    return sum;
  }

  return { enqueueRoute, enqueueTarget, activeCount };
}

/**
 * Persistent WhatsApp multi-agent routing store:
 * - routes: chatId → { agent_id, name, at } (active sticky route)
 * - aliases: lidJid → canonicalPnJid (keeps LID/PN twins in one isolated session)
 * - epochs: `${chatId}::${agent_id}` → positive integer (per-agent /new session resets)
 * - seenTargets: chatId → list of distinct target keys (enables multi-agent reply attribution)
 * - msgTargets: sentMsgId → { kind: 'agent'|'af', agent_id?, name? } (quoted-reply routing)
 * Backward-compatible with legacy `{ [chatId]: { agent_id, name } }` JSON files.
 */
export function createAgentRouteStore(dataDir, max = 5000, maxMsgTargets = 2000) {
  const file = join(dataDir, 'whatsapp-agent-routes.json');
  const routes = new Map();
  const aliases = new Map();
  const epochs = new Map();
  const seenTargets = new Map();
  const msgTargets = new Map();

  function loadMap(obj, target, validator) {
    if (!obj || typeof obj !== 'object') return;
    for (const [k, v] of Object.entries(obj)) {
      if (validator(k, v)) target.set(k, v);
    }
  }

  try {
    if (existsSync(file)) {
      const saved = JSON.parse(readFileSync(file, 'utf8'));
      if (saved && saved.__v === 2) {
        loadMap(saved.routes, routes, (_k, r) => r && typeof r.agent_id === 'string' && typeof r.name === 'string');
        loadMap(saved.aliases, aliases, (_k, v) => typeof v === 'string' && v.length > 0);
        loadMap(saved.epochs, epochs, (_k, v) => Number.isInteger(v) && v > 0);
        loadMap(saved.seenTargets, seenTargets, (_k, v) => Array.isArray(v));
        loadMap(saved.msgTargets, msgTargets, (_k, v) => v && (v.kind === 'af' || (v.kind === 'agent' && typeof v.agent_id === 'string' && typeof v.name === 'string')));
      } else {
        loadMap(saved, routes, (_k, r) => r && typeof r.agent_id === 'string' && typeof r.name === 'string');
      }
    }
  } catch {
    // A corrupt file only forgets routing metadata.
  }

  let saveTimer = null;
  function writeNow() {
    if (saveTimer) {
      clearTimeout(saveTimer);
      saveTimer = null;
    }
    try {
      mkdirSync(dataDir, { recursive: true, mode: 0o700 });
      const tmp = `${file}.tmp`;
      const payload = {
        __v: 2,
        routes: Object.fromEntries(routes),
        aliases: Object.fromEntries(aliases),
        epochs: Object.fromEntries(epochs),
        seenTargets: Object.fromEntries(seenTargets),
        msgTargets: Object.fromEntries(msgTargets),
      };
      writeFileSync(tmp, JSON.stringify(payload), { mode: 0o600 });
      renameSync(tmp, file);
    } catch {
      // Not fatal: routes still work in memory until the gateway restarts.
    }
  }

  function scheduleSave() {
    if (saveTimer) return;
    saveTimer = setTimeout(writeNow, 250);
    saveTimer.unref?.();
  }

  function trimMap(map, limit) {
    while (map.size > limit) {
      map.delete(map.keys().next().value);
    }
  }

  function resolveChatId(chatId) {
    const raw = String(chatId || '');
    return aliases.get(raw) || raw;
  }

  return {
    get: (chatId) => routes.get(resolveChatId(chatId)) || null,
    has: (chatId) => routes.has(resolveChatId(chatId)),
    set(chatId, route) {
      const cid = resolveChatId(chatId);
      routes.delete(cid);
      routes.set(cid, { agent_id: route.agent_id, name: route.name, at: Date.now() });
      trimMap(routes, max);
      writeNow();
    },
    delete(chatId) {
      if (routes.delete(resolveChatId(chatId))) writeNow();
    },
    canonicalChatId: resolveChatId,
    setAlias(lidJid, pnJid) {
      if (!lidJid || !pnJid || lidJid === pnJid) return pnJid || lidJid;
      if (aliases.get(lidJid) === pnJid) return pnJid;
      // Migrate any route stored under the old LID key onto the canonical PN key.
      const prevRoute = routes.get(lidJid);
      if (prevRoute && !routes.has(pnJid)) {
        routes.set(pnJid, prevRoute);
        routes.delete(lidJid);
      }
      const prevSeen = seenTargets.get(lidJid);
      if (prevSeen) {
        const merged = new Set([...(seenTargets.get(pnJid) || []), ...prevSeen]);
        seenTargets.set(pnJid, [...merged].slice(-20));
        seenTargets.delete(lidJid);
      }
      for (const [ek, ev] of [...epochs.entries()]) {
        if (ek.startsWith(`${lidJid}::`)) {
          const newKey = `${pnJid}::${ek.slice(lidJid.length + 2)}`;
          if (!epochs.has(newKey)) epochs.set(newKey, ev);
          epochs.delete(ek);
        }
      }
      aliases.delete(lidJid);
      aliases.set(lidJid, pnJid);
      trimMap(aliases, max);
      writeNow();
      return pnJid;
    },
    getEpoch(chatId, agentId) {
      const cid = resolveChatId(chatId);
      const val = epochs.get(`${cid}::${agentId}`);
      return val ? `r${val}` : '';
    },
    bumpEpoch(chatId, agentId) {
      const cid = resolveChatId(chatId);
      const key = `${cid}::${agentId}`;
      const next = (epochs.get(key) || 0) + 1;
      epochs.delete(key);
      epochs.set(key, next);
      trimMap(epochs, max * 2);
      writeNow();
      return `r${next}`;
    },
    recordTarget(chatId, targetKey) {
      const cid = resolveChatId(chatId);
      if (!cid || !targetKey) return;
      const list = (seenTargets.get(cid) || []).filter((k) => k !== targetKey);
      list.push(targetKey);
      seenTargets.delete(cid);
      seenTargets.set(cid, list.slice(-20));
      trimMap(seenTargets, max);
      scheduleSave();
    },
    recentTargets(chatId) {
      return [...(seenTargets.get(resolveChatId(chatId)) || [])];
    },
    isMultiAgent(chatId) {
      return (seenTargets.get(resolveChatId(chatId)) || []).length > 1;
    },
    rememberMessageTarget(msgId, target) {
      if (!msgId || !target) return;
      const clean = target.kind === 'af'
        ? { kind: 'af' }
        : { kind: 'agent', agent_id: String(target.agent_id), name: String(target.name) };
      msgTargets.delete(msgId);
      msgTargets.set(msgId, clean);
      trimMap(msgTargets, maxMsgTargets);
      scheduleSave();
    },
    getMessageTarget(msgId) {
      return (msgId && msgTargets.get(msgId)) || null;
    },
    flush: writeNow,
    clear() {
      routes.clear();
      aliases.clear();
      epochs.clear();
      seenTargets.clear();
      msgTargets.clear();
      writeNow();
    },
  };
}
