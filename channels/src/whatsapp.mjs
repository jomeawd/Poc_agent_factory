import { mkdirSync, rmSync, existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import pino from 'pino';
import {
  makeWASocket,
  useMultiFileAuthState,
  DisconnectReason,
  fetchLatestBaileysVersion,
  downloadMediaMessage,
} from '@whiskeysockets/baileys';
import {
  chunkText,
  formatPendingQuestionForWhatsApp,
  formatProposalForWhatsApp,
  isApprovalText,
  isBotTokenLike,
  isRejectionText,
  markdownToWhatsApp,
  redactSecrets,
} from './format.mjs';
import {
  classifyInboundWhatsAppMessage,
  normalizeWhatsAppJid,
  phoneFromJid,
  SELF_CHAT_REPLY_PREFIX,
} from './whatsapp_gate.mjs';
import {
  agentReplyPrefix,
  createAgentRouteStore,
  createKeyedWorkQueue,
  isExitText,
  parseAgentCode,
  parseAgentCommand,
  parseAgentFatherMention,
  parseAgentMention,
  stripAgentCode,
} from './wa_agents.mjs';

class BoundedSet {
  constructor(max = 512) {
    this.max = max;
    this.set = new Set();
  }
  add(v) {
    if (!v) return;
    this.set.add(v);
    while (this.set.size > this.max) {
      this.set.delete(this.set.values().next().value);
    }
  }
  has(v) {
    return Boolean(v) && this.set.has(v);
  }
}

function setBoundedMap(map, key, val, max = 500) {
  map.delete(key);
  map.set(key, val);
  while (map.size > max) {
    map.delete(map.keys().next().value);
  }
}

/** Manages Agent Father's Baileys WhatsApp Web gateway, QR pairing, and isolated multi-agent chat loop. */
const MAX_INBOUND_IMAGE_BYTES = 4 * 1024 * 1024;

export function createWhatsAppController({ dataDir, apiClient, channelsToken, onLog = console.error }) {
  const authDir = join(dataDir, 'whatsapp-auth');
  const logger = pino({ level: 'silent' });
  const recentlySentIds = new BoundedSet(1024);
  const seenMessageIds = new BoundedSet(2048);
  const workQueue = createKeyedWorkQueue();
  const typingState = new Map(); // sendChatId → { count, timer }
  const pendingQuestionByChat = new Map();
  const pendingProposalByChat = new Map();
  const failedCodeChats = new Map(); // canonicalChatId → timestamp of last failed #code attempt
  const FAILED_CODE_TTL_MS = 15 * 60 * 1000;
  const resolveCache = new Map(); // key → { route, at }
  const RESOLVE_CACHE_TTL_MS = 30 * 1000;
  const agentRoutes = createAgentRouteStore(dataDir);

  let sock = null;
  let status = 'disconnected'; // disconnected | pairing | connecting | connected | expired | error
  let qr = null;
  let phone = null;
  let name = null;
  let error = null;
  let connectedAtSec = 0;
  let reconnectTimer = null;
  let reconnectAttempts = 0;
  let generation = 0;
  let waiters = [];

  let accessMode = 'self_chat';
  let allowedUsers = [];

  const safeLog = (msg) => onLog(`[whatsapp] ${redactSecrets(msg, [channelsToken])}`);

  function hasRecentFailedCode(canonicalChatId) {
    const at = failedCodeChats.get(canonicalChatId) || 0;
    if (!at) return false;
    if (Date.now() - at >= FAILED_CODE_TTL_MS) {
      failedCodeChats.delete(canonicalChatId);
      return false;
    }
    return true;
  }

  function evictResolveCacheForAgent(agentId) {
    for (const [k, v] of [...resolveCache.entries()]) {
      if (v?.route?.agent_id === agentId) resolveCache.delete(k);
    }
  }

  function canonicalize(chatId, altChatId, senderId) {
    if (altChatId) {
      const canonicalChatId = agentRoutes.setAlias(chatId, altChatId);
      const pn = phoneFromJid(altChatId);
      return { canonicalChatId, canonicalSenderId: pn || senderId };
    }
    const canonicalChatId = agentRoutes.canonicalChatId(chatId);
    const canonicalSenderId = canonicalChatId.endsWith('@s.whatsapp.net')
      ? (phoneFromJid(canonicalChatId) || senderId)
      : senderId;
    return { canonicalChatId, canonicalSenderId };
  }

  /** Ref-counted typing indicator so parallel agents in one chat don't cancel each other's presence. */
  function startTypingKeepAlive(sendChatId) {
    const cur = typingState.get(sendChatId);
    if (cur) {
      cur.count += 1;
    } else {
      const sendComposing = () => {
        sock?.sendPresenceUpdate('composing', sendChatId).catch(() => {});
      };
      sendComposing();
      const timer = setInterval(sendComposing, 7000);
      timer.unref?.();
      typingState.set(sendChatId, { count: 1, timer });
    }
    let released = false;
    return () => {
      if (released) return;
      released = true;
      const st = typingState.get(sendChatId);
      if (!st) return;
      st.count -= 1;
      if (st.count <= 0) {
        clearInterval(st.timer);
        typingState.delete(sendChatId);
        sock?.sendPresenceUpdate('paused', sendChatId).catch(() => {});
      }
    };
  }

  function clearAllTyping() {
    for (const st of typingState.values()) {
      clearInterval(st.timer);
    }
    typingState.clear();
  }

  function notifyWaiters() {
    const list = waiters;
    waiters = [];
    for (const resolve of list) resolve();
  }

  function clearReconnect() {
    if (reconnectTimer) {
      clearTimeout(reconnectTimer);
      reconnectTimer = null;
    }
  }

  function hasSavedCreds() {
    const credsPath = join(authDir, 'creds.json');
    if (!existsSync(credsPath)) return false;
    try {
      const parsed = JSON.parse(readFileSync(credsPath, 'utf8'));
      return Boolean(parsed?.registered || parsed?.me?.id);
    } catch {
      return false;
    }
  }

  function clearAuthDir() {
    rmSync(authDir, { recursive: true, force: true });
    mkdirSync(authDir, { recursive: true, mode: 0o700 });
  }

  async function closeSocket(logoutFirst = false) {
    clearReconnect();
    clearAllTyping();
    generation++;
    const current = sock;
    sock = null;
    if (!current) return;
    try {
      if (logoutFirst) {
        await Promise.race([
          current.logout(),
          new Promise((r) => setTimeout(r, 3000)),
        ]);
      }
    } catch {
      // Ignore logout failure when already disconnected.
    }
    try {
      current.end(undefined);
    } catch {
      // Ignore socket teardown error.
    }
  }

  async function sendFormattedMessage(sendChatId, rawText, prefix, target = null) {
    const activeSock = sock;
    if (!activeSock) return;
    const formatted = markdownToWhatsApp(rawText);
    const maxBody = Math.max(1000, 3900 - prefix.length);
    const chunks = chunkText(formatted, maxBody);
    for (const chunk of chunks) {
      const payload = `${prefix}${chunk}`;
      const sent = await activeSock.sendMessage(sendChatId, { text: payload });
      if (sent?.key?.id) {
        recentlySentIds.add(sent.key.id);
        if (target) agentRoutes.rememberMessageTarget(sent.key.id, target);
      }
    }
  }

  async function sendWhatsAppReply(sendChatId, canonicalChatId, rawText, isSelfChat, { target = null, forcePrefix = false } = {}) {
    const labelAf = target?.kind === 'af' && (isSelfChat || forcePrefix || agentRoutes.isMultiAgent(canonicalChatId));
    const prefix = (isSelfChat || labelAf) ? SELF_CHAT_REPLY_PREFIX : '';
    if (target?.kind === 'af') {
      agentRoutes.recordTarget(canonicalChatId, 'af');
    }
    await sendFormattedMessage(sendChatId, rawText, prefix, target);
  }

  async function sendAgentReply(sendChatId, canonicalChatId, route, rawText, isSelfChat, { forcePrefix = false, images = [] } = {}) {
    agentRoutes.recordTarget(canonicalChatId, `agent:${route.agent_id}`);
    const prefix = (isSelfChat || forcePrefix || agentRoutes.isMultiAgent(canonicalChatId))
      ? agentReplyPrefix(route.name)
      : '';
    const target = { kind: 'agent', agent_id: route.agent_id, name: route.name };
    if (rawText) await sendFormattedMessage(sendChatId, rawText, prefix, target);
    // Images the agent generated: real photos, downloadable in WhatsApp.
    for (const img of Array.isArray(images) ? images.slice(0, 4) : []) {
      const activeSock = sock;
      if (!activeSock || typeof img?.data_base64 !== 'string') continue;
      const sent = await activeSock.sendMessage(sendChatId, {
        image: Buffer.from(img.data_base64, 'base64'),
        mimetype: img.mime_type || 'image/jpeg',
        ...(prefix ? { caption: prefix.trim() } : {}),
      });
      if (sent?.key?.id) {
        recentlySentIds.add(sent.key.id); // never read back as a new photo from the owner
        agentRoutes.rememberMessageTarget(sent.key.id, target);
      }
    }
  }

  function resolveNumberedQuestionReply(canonicalChatId, text) {
    const pq = pendingQuestionByChat.get(canonicalChatId);
    if (!pq || !Array.isArray(pq.questions) || pq.questions.length !== 1) return text;
    const q = pq.questions[0];
    if (!Array.isArray(q?.options) || q.options.length === 0) return text;
    const trimmed = text.trim();
    if (/^\d+$/.test(trimmed)) {
      const idx = Number(trimmed) - 1;
      if (idx >= 0 && idx < q.options.length) {
        return q.options[idx].label;
      }
    }
    if (q.multi_select && /^\d+(?:\s*[,;]\s*\d+)+$/.test(trimmed)) {
      const labels = trimmed
        .split(/[,;]/)
        .map((n) => q.options[Number(n.trim()) - 1]?.label)
        .filter(Boolean);
      if (labels.length > 0) return labels.join(', ');
    }
    return text;
  }

  async function handleAgentFatherTurn({ sendChatId, canonicalChatId, senderId, isSelfChat, text, pushName, forcePrefix = false }) {
    if (!sock) return;
    const stopTyping = startTypingKeepAlive(sendChatId);
    try {
      const pendingProp = pendingProposalByChat.get(canonicalChatId);
      if (pendingProp && pendingProp.status === 'pending') {
        if (pendingProp.action_type === 'create' && isBotTokenLike(text)) {
          try {
            const res = await apiClient.applyProposal(pendingProp.id, {
              channel: 'whatsapp',
              sender_id: senderId,
              is_self_chat: isSelfChat,
              telegram_token: text.trim(),
            });
            pendingProposalByChat.delete(canonicalChatId);
            const acct = res.agent?.channel_account || '';
            const uname = acct.replace(/^@/, '');
            const linkLine = uname ? `\n🔗 https://t.me/${uname}` : '';
            await sendWhatsAppReply(
              sendChatId,
              canonicalChatId,
              `✅ ${res.proposal?.result_note || 'Agent created and deployment started.'}${linkLine}`,
              isSelfChat,
              { target: { kind: 'af' }, forcePrefix }
            );
          } catch (err) {
            await sendWhatsAppReply(
              sendChatId,
              canonicalChatId,
              `❌ Could not deploy agent: ${err?.message || 'Validation failed.'}`,
              isSelfChat,
              { target: { kind: 'af' }, forcePrefix }
            );
          }
          return;
        }

        if (pendingProp.action_type !== 'create' && isApprovalText(text)) {
          try {
            const res = await apiClient.applyProposal(pendingProp.id, {
              channel: 'whatsapp',
              sender_id: senderId,
              is_self_chat: isSelfChat,
            });
            pendingProposalByChat.delete(canonicalChatId);
            await sendWhatsAppReply(
              sendChatId,
              canonicalChatId,
              `✅ Applied: ${res.proposal?.result_note || res.proposal?.title || 'Done.'}`,
              isSelfChat,
              { target: { kind: 'af' }, forcePrefix }
            );
          } catch (err) {
            await sendWhatsAppReply(
              sendChatId,
              canonicalChatId,
              `❌ Could not apply action: ${err?.message || 'Error.'}`,
              isSelfChat,
              { target: { kind: 'af' }, forcePrefix }
            );
          }
          return;
        }

        if (isRejectionText(text)) {
          try {
            await apiClient.rejectProposal(pendingProp.id, {
              channel: 'whatsapp',
              sender_id: senderId,
              is_self_chat: isSelfChat,
            });
            pendingProposalByChat.delete(canonicalChatId);
            await sendWhatsAppReply(sendChatId, canonicalChatId, '❌ Action dismissed.', isSelfChat, { target: { kind: 'af' }, forcePrefix });
          } catch (err) {
            await sendWhatsAppReply(sendChatId, canonicalChatId, `⚠️ ${err?.message || 'Could not dismiss.'}`, isSelfChat, { target: { kind: 'af' }, forcePrefix });
          }
          return;
        }
      }

      const resolvedMessage = resolveNumberedQuestionReply(canonicalChatId, text);
      if (/^\/(new|newchat|reset)\b/i.test(resolvedMessage.trim())) {
        pendingQuestionByChat.delete(canonicalChatId);
        pendingProposalByChat.delete(canonicalChatId);
      }

      const res = await apiClient.sendTurn({
        channel: 'whatsapp',
        external_chat_id: canonicalChatId,
        sender_id: senderId,
        sender_name: pushName || '',
        is_self_chat: isSelfChat,
        message: resolvedMessage,
      });

      pendingQuestionByChat.delete(canonicalChatId);
      pendingProposalByChat.delete(canonicalChatId);

      const parts = [];
      if (res.reply) parts.push(res.reply);
      if (res.pending_question && Array.isArray(res.pending_question.questions) && res.pending_question.questions.length > 0) {
        setBoundedMap(pendingQuestionByChat, canonicalChatId, res.pending_question, 500);
        parts.push(formatPendingQuestionForWhatsApp(res.pending_question));
      }
      const pendingList = Array.isArray(res.pending_proposals) ? res.pending_proposals : [];
      const latestPending = pendingList.find((p) => p && p.status === 'pending');
      if (latestPending) {
        setBoundedMap(pendingProposalByChat, canonicalChatId, latestPending, 500);
        parts.push(formatProposalForWhatsApp(latestPending));
      }

      if (parts.length > 0) {
        await sendWhatsAppReply(sendChatId, canonicalChatId, parts.join('\n\n'), isSelfChat, { target: { kind: 'af' }, forcePrefix });
      }
    } catch (err) {
      await sendWhatsAppReply(
        sendChatId,
        canonicalChatId,
        `⚠️ ${err?.message || 'Agent Father could not answer right now.'}`,
        isSelfChat,
        { target: { kind: 'af' }, forcePrefix }
      ).catch(() => {});
    } finally {
      stopTyping();
    }
  }

  async function resolveCodeFast(code) {
    const cacheKey = `code:${code}`;
    const cached = resolveCache.get(cacheKey);
    if (cached && Date.now() - cached.at < RESOLVE_CACHE_TTL_MS) {
      return cached.route;
    }
    const res = await apiClient.resolveAgent({ code });
    const route = { agent_id: res.agent_id, name: res.name };
    setBoundedMap(resolveCache, cacheKey, { route, at: Date.now() }, 500);
    return route;
  }

  async function resolveCodeWithRetry(code, sendChatId) {
    const stopTyping = startTypingKeepAlive(sendChatId);
    try {
      let lastErr = null;
      for (let attempt = 0; attempt < 5; attempt += 1) {
        await new Promise((r) => setTimeout(r, 2000));
        try {
          const res = await apiClient.resolveAgent({ code });
          const route = { agent_id: res.agent_id, name: res.name };
          setBoundedMap(resolveCache, `code:${code}`, { route, at: Date.now() }, 500);
          return route;
        } catch (err) {
          lastErr = err;
          if (err?.status === 409 && /starting up/i.test(String(err?.message || '')) && attempt < 4) {
            continue;
          }
          throw err;
        }
      }
      throw lastErr;
    } finally {
      stopTyping();
    }
  }

  async function resolveMentionFast(agentName) {
    const mKey = `name:${agentName.toLowerCase()}`;
    const cached = resolveCache.get(mKey);
    if (cached && Date.now() - cached.at < RESOLVE_CACHE_TTL_MS) {
      return cached.route;
    }
    try {
      const res = await apiClient.resolveAgent({ name: agentName, owner: true });
      const route = { agent_id: res.agent_id, name: res.name };
      setBoundedMap(resolveCache, mKey, { route, at: Date.now() }, 500);
      return route;
    } catch (err) {
      if (err?.status === 404) return null;
      throw err;
    }
  }

  async function runAgentTurn({ sendChatId, canonicalChatId, senderId, isSelfChat, route, body, introHeader = '', via = 'sticky', forcePrefix = false, media = null }) {
    if (!sock) return;
    const stopTyping = startTypingKeepAlive(sendChatId);
    try {
      const epoch = agentRoutes.getEpoch(canonicalChatId, route.agent_id);
      const payload = { agent_id: route.agent_id, sender_id: senderId, text: body || '' };
      if (media) payload.image = await downloadInboundImage(media.msg);
      if (epoch) payload.session_epoch = epoch;
      const res = await apiClient.agentMessage(payload);
      const images = Array.isArray(res.images) ? res.images : [];
      const replyText = res.reply || (images.length ? '' : '…');
      await sendAgentReply(
        sendChatId,
        canonicalChatId,
        route,
        replyText || introHeader ? `${introHeader}${replyText}` : '',
        isSelfChat,
        { forcePrefix, images }
      );
    } catch (err) {
      if (err?.status === 404 || err?.status === 409) {
        evictResolveCacheForAgent(route.agent_id);
      }
      if (err?.status === 404 && via === 'sticky' && agentRoutes.get(canonicalChatId)?.agent_id === route.agent_id) {
        agentRoutes.delete(canonicalChatId);
      }
      await sendAgentReply(
        sendChatId,
        canonicalChatId,
        route,
        `⚠️ ${err?.message || `${route.name} could not answer right now.`}`,
        isSelfChat,
        { forcePrefix }
      ).catch(() => {});
    } finally {
      stopTyping();
    }
  }

  /** Downloads a received photo for the agent: {mime_type, data_base64}. */
  async function downloadInboundImage(msg) {
    const buf = await downloadMediaMessage(msg, 'buffer', {}, { logger, reuploadRequest: sock.updateMediaMessage });
    if (!buf?.length) throw new Error('This photo could not be downloaded. Send it again.');
    if (buf.length > MAX_INBOUND_IMAGE_BYTES) throw new Error('This photo is too large (4 MB max).');
    const im = msg.message?.imageMessage
      || msg.message?.ephemeralMessage?.message?.imageMessage
      || msg.message?.viewOnceMessage?.message?.imageMessage
      || msg.message?.viewOnceMessageV2?.message?.imageMessage;
    const mime = String(im?.mimetype || 'image/jpeg').split(';')[0].trim().toLowerCase();
    return { mime_type: mime, data_base64: buf.toString('base64') };
  }

  /**
   * Routes one inbound message in a fast serialized per-chat lane, then dispatches the slow
   * LLM turn onto an isolated per-(canonicalChatId, targetKey) lane so talking to multiple
   * agents (and Agent Father) happens concurrently with zero cross-talk or head-of-line blocking.
   */
  function dispatchInboundMessage({ sendChatId, altChatId, senderId, isSelfChat, text, quotedId, pushName, canUseAgentFather, imageMsg = null }) {
    const { canonicalChatId, canonicalSenderId } = canonicalize(sendChatId, altChatId, senderId);
    // A photo goes to the agent with its caption (downloaded only when an agent takes the turn).
    const media = imageMsg ? { msg: imageMsg } : null;
    const photoOnly = Boolean(media) && !text;
    const runTarget = (targetKey, fn) => {
      workQueue.enqueueTarget(canonicalChatId, targetKey, fn);
    };

    workQueue.enqueueRoute(canonicalChatId, async () => {
      const current = agentRoutes.get(canonicalChatId);
      const explicitCode = parseAgentCode(text);
      const afMention = canUseAgentFather ? parseAgentFatherMention(text) : null;
      const cmdInfo = parseAgentCommand(text);
      const quotedTarget = quotedId ? agentRoutes.getMessageTarget(quotedId) : null;

      // 1. Explicit exit command
      if (isExitText(text) || cmdInfo?.cmd === 'exit') {
        if (current) {
          agentRoutes.delete(canonicalChatId);
          failedCodeChats.delete(canonicalChatId);
          const back = canUseAgentFather ? ' You are back with Agent Father.' : ' Open an agent link to talk again.';
          runTarget('sys', () => sendWhatsAppReply(sendChatId, canonicalChatId, `👋 You left the chat with *${current.name}*.${back}`, isSelfChat));
          return;
        }
        if (hasRecentFailedCode(canonicalChatId)) {
          failedCodeChats.delete(canonicalChatId);
          return;
        }
        if (!canUseAgentFather) return;
      }

      // 2. Explicit @AgentFather mention (owner/allowlisted only)
      if (afMention) {
        failedCodeChats.delete(canonicalChatId);
        if (!afMention.rest) {
          if (current) agentRoutes.delete(canonicalChatId);
          runTarget('af', () => sendWhatsAppReply(
            sendChatId,
            canonicalChatId,
            current
              ? `⚡ Switched back from *${current.name}* to *Agent Father*.`
              : '⚡ You are chatting with *Agent Father*.',
            isSelfChat,
            { target: { kind: 'af' }, forcePrefix: true }
          ));
          return;
        }
        runTarget('af', () => handleAgentFatherTurn({
          sendChatId,
          canonicalChatId,
          senderId: canonicalSenderId,
          isSelfChat,
          text: afMention.rest,
          pushName,
          forcePrefix: true,
        }));
        return;
      }

      // 3. Slash commands handled cleanly without triggering agent 422 errors
      if (cmdInfo) {
        if (cmdInfo.cmd === 'agents') {
          if (canUseAgentFather) {
            failedCodeChats.delete(canonicalChatId);
            runTarget('af', () => handleAgentFatherTurn({
              sendChatId,
              canonicalChatId,
              senderId: canonicalSenderId,
              isSelfChat,
              text: '/agents',
              pushName,
              forcePrefix: Boolean(current),
            }));
          } else {
            const msg = current
              ? `💬 Active agent: *${current.name}*. Send another agent link (#code) to switch, or *exit* to leave.`
              : 'Send an agent link (#code) to start chatting with an agent.';
            runTarget('sys', () => sendWhatsAppReply(sendChatId, canonicalChatId, msg, isSelfChat));
          }
          return;
        }

        if (cmdInfo.cmd === 'status' || cmdInfo.cmd === 'whoami') {
          const recent = agentRoutes.recentTargets(canonicalChatId);
          const lines = [];
          lines.push(current
            ? `💬 Active agent: *${current.name}*`
            : (canUseAgentFather ? '⚡ Active assistant: *Agent Father*' : 'No active agent in this chat.'));
          if (recent.length > 1) {
            lines.push(`Threads in this chat: ${recent.length} (swipe-reply to any message to talk directly to that agent without switching).`);
          }
          lines.push(canUseAgentFather
            ? 'Tips: `@Name: message` to message in parallel · `/new` to reset current thread · `exit` to leave active agent · `/agents` to list all.'
            : 'Tips: send `#code` to switch agents · swipe-reply to continue a previous agent thread · `/new` to reset · `exit` to leave.');
          runTarget('sys', () => sendWhatsAppReply(sendChatId, canonicalChatId, lines.join('\n'), isSelfChat));
          return;
        }

        if (cmdInfo.cmd === 'new' || cmdInfo.cmd === 'newchat' || cmdInfo.cmd === 'reset') {
          const resetAgent = quotedTarget?.kind === 'agent'
            ? { agent_id: quotedTarget.agent_id, name: quotedTarget.name }
            : current;
          if (resetAgent && quotedTarget?.kind !== 'af') {
            agentRoutes.bumpEpoch(canonicalChatId, resetAgent.agent_id);
            runTarget(`agent:${resetAgent.agent_id}`, () => sendAgentReply(
              sendChatId,
              canonicalChatId,
              resetAgent,
              `🆕 Started a fresh conversation with *${resetAgent.name}*. Other agents and chats are unaffected.`,
              isSelfChat,
              { forcePrefix: quotedTarget?.kind === 'agent' }
            ));
            return;
          }
          if (canUseAgentFather) {
            failedCodeChats.delete(canonicalChatId);
            runTarget('af', () => handleAgentFatherTurn({
              sendChatId,
              canonicalChatId,
              senderId: canonicalSenderId,
              isSelfChat,
              text: '/new',
              pushName,
            }));
          } else {
            runTarget('sys', () => sendWhatsAppReply(sendChatId, canonicalChatId, 'Send a valid agent link (#code) to start a conversation.', isSelfChat));
          }
          return;
        }

        if (cmdInfo.cmd === 'help') {
          if (current || !canUseAgentFather) {
            const helpLines = [
              '*WhatsApp Agent Commands*',
              '• Send `#code` to open or switch to an agent',
              canUseAgentFather ? '• `@AgentName: question` to message any agent in parallel' : null,
              '• Swipe-reply to any agent message to respond directly to that agent',
              '• `/new` — reset only the current agent session',
              '• `/status` — see active agent & thread tips',
              canUseAgentFather ? '• `/agents` — list all your agents' : null,
              '• `exit` — leave the active agent',
            ].filter(Boolean);
            runTarget('sys', () => sendWhatsAppReply(sendChatId, canonicalChatId, helpLines.join('\n'), isSelfChat));
          } else {
            runTarget('af', () => handleAgentFatherTurn({
              sendChatId,
              canonicalChatId,
              senderId: canonicalSenderId,
              isSelfChat,
              text: '/help',
              pushName,
            }));
          }
          return;
        }
      }

      // 4. Explicit #code (anyone with the agent's link)
      if (explicitCode) {
        const body = stripAgentCode(text);
        let route = null;
        try {
          route = await resolveCodeFast(explicitCode);
        } catch (err) {
          if (err?.status === 409 && /starting up/i.test(String(err?.message || ''))) {
            // Do NOT block other agents while this newly created agent finishes booting.
            if (current) agentRoutes.delete(canonicalChatId);
            failedCodeChats.delete(canonicalChatId);
            runTarget(`code:${explicitCode}`, async () => {
              try {
                const readyRoute = await resolveCodeWithRetry(explicitCode, sendChatId);
                agentRoutes.set(canonicalChatId, readyRoute);
                if (!body && !media) {
                  await sendAgentReply(
                    sendChatId,
                    canonicalChatId,
                    readyRoute,
                    `💬 You are now chatting with *${readyRoute.name}*. Send *exit* to leave.`,
                    isSelfChat,
                    { forcePrefix: true }
                  );
                  return;
                }
                await runAgentTurn({
                  sendChatId,
                  canonicalChatId,
                  senderId: canonicalSenderId,
                  isSelfChat,
                  route: readyRoute,
                  body,
                  introHeader: `💬 _Connected to *${readyRoute.name}* (send *exit* to leave)_\n\n`,
                  via: 'code',
                  forcePrefix: true,
                  media,
                });
              } catch (retryErr) {
                if (!isSelfChat) setBoundedMap(failedCodeChats, canonicalChatId, Date.now(), 500);
                await sendWhatsAppReply(sendChatId, canonicalChatId, `⚠️ ${retryErr?.message || 'This agent is not available right now.'}`, isSelfChat).catch(() => {});
              }
            });
            return;
          }
          if (err?.status === 404 && !canUseAgentFather && !current) return;
          agentRoutes.delete(canonicalChatId);
          if (!isSelfChat) setBoundedMap(failedCodeChats, canonicalChatId, Date.now(), 500);
          runTarget('sys', () => sendWhatsAppReply(sendChatId, canonicalChatId, `⚠️ ${err?.message || 'This agent is not available right now.'}`, isSelfChat));
          return;
        }

        failedCodeChats.delete(canonicalChatId);
        const switched = !current || current.agent_id !== route.agent_id;
        agentRoutes.set(canonicalChatId, route);
        agentRoutes.recordTarget(canonicalChatId, `agent:${route.agent_id}`);
        if (!body && !media) {
          if (switched) {
            runTarget(`agent:${route.agent_id}`, () => sendAgentReply(
              sendChatId,
              canonicalChatId,
              route,
              `💬 You are now chatting with *${route.name}*. Send *exit* to leave.`,
              isSelfChat,
              { forcePrefix: true }
            ));
          }
          return;
        }
        const introHeader = switched ? `💬 _Connected to *${route.name}* (send *exit* to leave)_\n\n` : '';
        runTarget(`agent:${route.agent_id}`, () => runAgentTurn({
          sendChatId,
          canonicalChatId,
          senderId: canonicalSenderId,
          isSelfChat,
          route,
          body,
          introHeader,
          via: 'code',
          forcePrefix: switched,
          media,
        }));
        return;
      }

      // 5. Explicit @AgentName mention (owner/allowlisted only) — runs in parallel across agents!
      const mention = canUseAgentFather ? parseAgentMention(text) : null;
      if (mention) {
        let route = null;
        try {
          route = await resolveMentionFast(mention.name);
        } catch (err) {
          runTarget('sys', () => sendWhatsAppReply(sendChatId, canonicalChatId, `⚠️ ${err?.message || 'This agent is not available right now.'}`, isSelfChat));
          return;
        }
        if (route) {
          failedCodeChats.delete(canonicalChatId);
          agentRoutes.recordTarget(canonicalChatId, `agent:${route.agent_id}`);
          if (!mention.rest) {
            const switched = !current || current.agent_id !== route.agent_id;
            agentRoutes.set(canonicalChatId, route);
            if (switched) {
              runTarget(`agent:${route.agent_id}`, () => sendAgentReply(
                sendChatId,
                canonicalChatId,
                route,
                `💬 You are now chatting with *${route.name}*. Send *exit* to leave.`,
                isSelfChat,
                { forcePrefix: true }
              ));
            }
            return;
          }
          // Only set sticky route if none is active yet, so parallel "@A: q1" / "@B: q2" never hijack each other!
          const mentionCmd = parseAgentCommand(mention.rest);
          if (mentionCmd && (mentionCmd.cmd === 'new' || mentionCmd.cmd === 'newchat' || mentionCmd.cmd === 'reset')) {
            agentRoutes.bumpEpoch(canonicalChatId, route.agent_id);
            runTarget(`agent:${route.agent_id}`, () => sendAgentReply(
              sendChatId,
              canonicalChatId,
              route,
              `🆕 Started a fresh conversation with *${route.name}*. Other agents and chats are unaffected.`,
              isSelfChat,
              { forcePrefix: true }
            ));
            return;
          }
          if (!current) {
            agentRoutes.set(canonicalChatId, route);
          }
          runTarget(`agent:${route.agent_id}`, () => runAgentTurn({
            sendChatId,
            canonicalChatId,
            senderId: canonicalSenderId,
            isSelfChat,
            route,
            body: mention.rest,
            via: 'mention',
            forcePrefix: true,
            media,
          }));
          return;
        }
        // Not an agent name: fall through to quoted-reply / Agent Father.
      }

      // 6. Native WhatsApp swipe-to-reply routing (never alters sticky route!)
      if (quotedTarget?.kind === 'agent') {
        const qRoute = { agent_id: quotedTarget.agent_id, name: quotedTarget.name };
        failedCodeChats.delete(canonicalChatId);
        runTarget(`agent:${qRoute.agent_id}`, () => runAgentTurn({
          sendChatId,
          canonicalChatId,
          senderId: canonicalSenderId,
          isSelfChat,
          route: qRoute,
          body: text,
          via: 'quote',
          forcePrefix: true,
          media,
        }));
        return;
      }
      if (photoOnly && (quotedTarget?.kind === 'af' || !current)) {
        // Agent Father on WhatsApp reads text only; a photo is for an agent.
        if (canUseAgentFather || current) {
          runTarget('sys', () => sendWhatsAppReply(sendChatId, canonicalChatId, '📷 Photos are read by agents: open an agent link (#code) first, then send the photo.', isSelfChat));
        }
        return;
      }
      if (quotedTarget?.kind === 'af' && canUseAgentFather) {
        runTarget('af', () => handleAgentFatherTurn({
          sendChatId,
          canonicalChatId,
          senderId: canonicalSenderId,
          isSelfChat,
          text,
          pushName,
          forcePrefix: Boolean(current),
        }));
        return;
      }

      // 7. Sticky agent route
      if (current) {
        failedCodeChats.delete(canonicalChatId);
        runTarget(`agent:${current.agent_id}`, () => runAgentTurn({
          sendChatId,
          canonicalChatId,
          senderId: canonicalSenderId,
          isSelfChat,
          route: current,
          body: text,
          via: 'sticky',
          media,
        }));
        return;
      }

      // 8. Recent failed #code attempt (fixes dead-code UX for external customers)
      if (!isSelfChat && hasRecentFailedCode(canonicalChatId)) {
        runTarget('sys', () => sendWhatsAppReply(
          sendChatId,
          canonicalChatId,
          '⚠️ No agent is active in this chat. Send a valid agent link (#code) to start chatting.',
          isSelfChat
        ));
        return;
      }

      // 9. Agent Father fallback (authorized senders only)
      if (canUseAgentFather) {
        runTarget('af', () => handleAgentFatherTurn({
          sendChatId,
          canonicalChatId,
          senderId: canonicalSenderId,
          isSelfChat,
          text,
          pushName,
        }));
      }
    });
  }

  async function resolveWaVersion() {
    try {
      const res = await Promise.race([
        fetchLatestBaileysVersion(),
        new Promise((_, reject) => setTimeout(() => reject(new Error('version fetch timeout')), 5000)),
      ]);
      return res?.version;
    } catch {
      return undefined;
    }
  }

  /** Downloads a WhatsApp voice note / audio message and transcribes it via TinyASR (auto AR-EG/EN/FR). */
  async function transcribeWhatsAppVoice(activeSock, rawMsg, audioInfo, sendChatId) {
    const stopTyping = startTypingKeepAlive(sendChatId);
    try {
      const buf = await Promise.race([
        downloadMediaMessage(
          rawMsg,
          'buffer',
          {},
          { logger, reuploadRequest: activeSock.updateMediaMessage }
        ),
        new Promise((_, reject) => setTimeout(() => reject(new Error('Voice download timed out')), 20000)),
      ]);
      if (!Buffer.isBuffer(buf) || buf.length === 0) {
        return { text: '', error: 'Could not download the voice note.' };
      }
      if (buf.length > 12 * 1024 * 1024) {
        return { text: '', error: 'Voice note is too large (max 12 MB).' };
      }
      const res = await apiClient.transcribeVoice({
        audio_base64: buf.toString('base64'),
        mime_type: audioInfo?.mimetype || 'audio/ogg; codecs=opus',
        language: 'auto',
      });
      const text = typeof res?.text === 'string' ? res.text.trim() : '';
      return { text, language: res?.language || '', error: null };
    } catch (err) {
      safeLog(`voice transcribe error: ${err?.message || 'unknown'}`);
      return { text: '', error: err?.message || 'Could not transcribe voice note right now.' };
    } finally {
      stopTyping();
    }
  }

  function dispatchVoiceMessage({ activeSock, rawMsg, audioInfo, sendChatId, altChatId, senderId, isSelfChat, quotedId, pushName, canUseAgentFather }) {
    const { canonicalChatId } = canonicalize(sendChatId, altChatId, senderId);
    const quotedTarget = quotedId ? agentRoutes.getMessageTarget(quotedId) : null;
    const sticky = agentRoutes.get(canonicalChatId);
    const laneKey = quotedTarget?.kind === 'agent'
      ? `agent:${quotedTarget.agent_id}`
      : (quotedTarget?.kind === 'af' ? 'af' : (sticky ? `agent:${sticky.agent_id}` : 'af'));

    workQueue.enqueueTarget(canonicalChatId, laneKey, async () => {
      const result = await transcribeWhatsAppVoice(activeSock, rawMsg, audioInfo, sendChatId);
      if (!result.text) {
        const msgText = result.error
          ? `⚠️ ${result.error}`
          : '🎙️ I could not hear clear speech in that voice note. Please try again or type your message.';
        await sendWhatsAppReply(sendChatId, canonicalChatId, msgText, isSelfChat).catch(() => {});
        return;
      }
      dispatchInboundMessage({
        sendChatId,
        altChatId,
        senderId,
        isSelfChat,
        text: result.text,
        quotedId,
        pushName,
        canUseAgentFather,
      });
    });
  }

  async function openSocket(gen) {
    mkdirSync(authDir, { recursive: true, mode: 0o700 });
    const { state, saveCreds } = await useMultiFileAuthState(authDir);
    const version = await resolveWaVersion();
    if (gen !== generation) return;

    const nextSock = makeWASocket({
      ...(version ? { version } : {}),
      auth: state,
      logger,
      printQRInTerminal: false,
      browser: ['Agent Factory', 'Chrome', '120.0'],
      syncFullHistory: false,
      markOnlineOnConnect: false,
      getMessage: async () => ({ conversation: '' }),
    });
    sock = nextSock;

    nextSock.ev.on('creds.update', () => {
      if (gen !== generation) return;
      saveCreds().catch((err) => safeLog(`saveCreds error: ${err?.message}`));
    });

    nextSock.ev.on('connection.update', (update) => {
      if (gen !== generation) return;
      const { connection, lastDisconnect, qr: nextQr } = update;

      if (nextQr) {
        status = 'pairing';
        qr = nextQr;
        error = null;
        notifyWaiters();
      }

      if (connection === 'open') {
        reconnectAttempts = 0;
        status = 'connected';
        qr = null;
        error = null;
        phone = phoneFromJid(nextSock.user?.id || '');
        name = nextSock.user?.name || nextSock.user?.verifiedName || null;
        const ownPn = normalizeWhatsAppJid(nextSock.user?.id || '');
        const ownLidNorm = normalizeWhatsAppJid(nextSock.user?.lid || '');
        if (ownPn && ownLidNorm && ownPn !== ownLidNorm) {
          agentRoutes.setAlias(ownLidNorm, ownPn);
        }
        connectedAtSec = Math.floor(Date.now() / 1000) - 5;
        notifyWaiters();
        return;
      }

      if (connection === 'close') {
        clearAllTyping();
        const statusCode = lastDisconnect?.error?.output?.statusCode;
        const msgText = String(lastDisconnect?.error?.message || '');

        if (statusCode === DisconnectReason.loggedOut) {
          clearAuthDir();
          sock = null;
          status = 'disconnected';
          qr = null;
          phone = null;
          name = null;
          error = 'WhatsApp was logged out from your phone. Scan the QR code again to reconnect.';
          notifyWaiters();
          return;
        }

        if (statusCode === DisconnectReason.connectionReplaced) {
          sock = null;
          status = 'disconnected';
          qr = null;
          error = 'WhatsApp session was replaced by another connection.';
          notifyWaiters();
          return;
        }

        if (msgText.toLowerCase().includes('qr refs attempts ended') || (status === 'pairing' && !hasSavedCreds() && statusCode === 408)) {
          clearAuthDir();
          sock = null;
          status = 'expired';
          qr = null;
          error = 'QR code expired before scanning. Click Connect WhatsApp to generate a new QR.';
          notifyWaiters();
          return;
        }

        if (statusCode === DisconnectReason.restartRequired || statusCode === 515) {
          status = 'connecting';
          qr = null;
          clearReconnect();
          reconnectTimer = setTimeout(() => {
            if (gen === generation) openSocket(gen).catch((e) => safeLog(e.message));
          }, 1000);
          return;
        }

        // Only auto-reconnect when credentials exist (paired session); don't hammer while unpaired.
        if (hasSavedCreds()) {
          status = 'connecting';
          const delay = Math.min(30000, 2000 * Math.pow(2, Math.min(reconnectAttempts, 4)));
          reconnectAttempts++;
          clearReconnect();
          reconnectTimer = setTimeout(() => {
            if (gen === generation) openSocket(gen).catch((e) => safeLog(e.message));
          }, delay);
        } else {
          status = 'error';
          qr = null;
          error = msgText || 'Could not reach WhatsApp Web. Try again.';
          notifyWaiters();
        }
      }
    });

    nextSock.ev.on('messages.upsert', ({ messages, type }) => {
      if (gen !== generation) return;
      for (const msg of messages || []) {
        const decision = classifyInboundWhatsAppMessage({
          msg,
          upsertType: type,
          ownJid: nextSock.user?.id || '',
          ownLid: nextSock.user?.lid || '',
          accessMode,
          allowedUsers,
          recentlySentIds,
          seenMessageIds,
          minTimestampSec: connectedAtSec,
        });
        if (!decision.accept) {
          const c = decision.candidate;
          if (!c) continue;
          const canon = agentRoutes.canonicalChatId(c.altChatId || c.chatId);
          const quotedTarget = c.quotedId ? agentRoutes.getMessageTarget(c.quotedId) : null;
          const relevant = agentRoutes.has(c.chatId)
            || agentRoutes.has(canon)
            || Boolean(parseAgentCode(c.text))
            || hasRecentFailedCode(canon)
            || quotedTarget?.kind === 'agent';
          if (!relevant) continue;
          if (msg.key?.id) seenMessageIds.add(msg.key.id);
          if (c.isAudio) {
            dispatchVoiceMessage({
              activeSock: nextSock,
              rawMsg: msg,
              audioInfo: c.audioInfo,
              sendChatId: c.chatId,
              altChatId: c.altChatId || '',
              senderId: c.senderId,
              isSelfChat: false,
              quotedId: c.quotedId || null,
              pushName: msg.pushName || '',
              canUseAgentFather: false,
            });
            continue;
          }
          dispatchInboundMessage({
            sendChatId: c.chatId,
            altChatId: c.altChatId || '',
            senderId: c.senderId,
            isSelfChat: false,
            text: c.text,
            quotedId: c.quotedId || null,
            pushName: msg.pushName || '',
            canUseAgentFather: false,
            imageMsg: c.hasImage ? msg : null,
          });
          continue;
        }
        if (msg.key?.id) seenMessageIds.add(msg.key.id);
        if (decision.isAudio) {
          dispatchVoiceMessage({
            activeSock: nextSock,
            rawMsg: msg,
            audioInfo: decision.audioInfo,
            sendChatId: decision.chatId,
            altChatId: decision.altChatId || '',
            senderId: decision.senderId,
            isSelfChat: decision.isSelfChat,
            quotedId: decision.quotedId || null,
            pushName: msg.pushName || '',
            canUseAgentFather: true,
          });
          continue;
        }
        dispatchInboundMessage({
          sendChatId: decision.chatId,
          altChatId: decision.altChatId || '',
          senderId: decision.senderId,
          isSelfChat: decision.isSelfChat,
          text: decision.text,
          quotedId: decision.quotedId || null,
          pushName: msg.pushName || '',
          canUseAgentFather: true,
          imageMsg: decision.hasImage ? msg : null,
        });
      }
    });
  }

  async function connect({ reset = false, access_mode: mode, allowed_users: users } = {}) {
    if (mode) accessMode = mode;
    if (Array.isArray(users)) allowedUsers = users;

    if (!reset && status === 'connected' && sock) {
      return getStatus();
    }

    await closeSocket(reset);
    if (reset || !hasSavedCreds()) {
      clearAuthDir();
      phone = null;
      name = null;
    }
    status = hasSavedCreds() ? 'connecting' : 'pairing';
    qr = null;
    error = null;
    reconnectAttempts = 0;

    const myGen = generation;
    openSocket(myGen).catch((err) => {
      if (myGen === generation) {
        status = 'error';
        error = err?.message || 'WhatsApp connection failed';
        notifyWaiters();
      }
    });

    // Wait briefly (up to 8s) so the initial QR code or open event returns immediately to the UI.
    await Promise.race([
      new Promise((resolve) => {
        if (qr || status === 'connected' || status === 'error' || status === 'expired') {
          resolve();
          return;
        }
        waiters.push(resolve);
      }),
      new Promise((resolve) => setTimeout(resolve, 8000)),
    ]);

    return getStatus();
  }

  async function close() {
    agentRoutes.flush();
    await closeSocket(false);
  }

  async function disconnect() {
    await closeSocket(true);
    clearAuthDir();
    status = 'disconnected';
    qr = null;
    phone = null;
    name = null;
    error = null;
    pendingQuestionByChat.clear();
    pendingProposalByChat.clear();
    failedCodeChats.clear();
    resolveCache.clear();
    agentRoutes.clear();
    notifyWaiters();
    return getStatus();
  }

  function setPolicy({ access_mode: mode, allowed_users: users } = {}) {
    if (mode && ['self_chat', 'allowlist', 'open'].includes(mode)) {
      accessMode = mode;
    }
    if (Array.isArray(users)) {
      allowedUsers = users.map((u) => String(u).replace(/\D+/g, '')).filter(Boolean);
    }
    return getStatus();
  }

  async function resumeIfPaired() {
    if (hasSavedCreds()) {
      await connect({ reset: false });
    }
  }

  function getStatus() {
    return {
      status,
      connected: status === 'connected',
      qr,
      phone,
      name,
      error,
      access_mode: accessMode,
      allowed_users: allowedUsers,
      in_flight: workQueue.activeCount(),
    };
  }

  return { connect, close, disconnect, setPolicy, resumeIfPaired, status: getStatus };
}
