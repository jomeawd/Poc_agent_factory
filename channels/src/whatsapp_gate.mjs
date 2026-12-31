/**
 * Pure WhatsApp inbound message classifier and JID/LID helpers.
 * Kept side-effect free so access control and echo-loop guards are strictly unit-tested.
 */

export const SELF_CHAT_REPLY_PREFIX = '⚡ *Agent Father*\n';
/** Agent replies in the owner's self-chat start with "🤖 *Name*" (see wa_agents.mjs). */
const AGENT_SELF_REPLY_RE = /^🤖 \*[^*\n]{1,60}\*\n/;

/** Normalizes a Baileys JID/LID by stripping the multi-device `:device` suffix. */
export function normalizeWhatsAppJid(jid) {
  const raw = String(jid ?? '').trim();
  if (!raw) return '';
  const at = raw.indexOf('@');
  if (at === -1) return raw;
  const user = raw.slice(0, at).split(':')[0];
  const domain = raw.slice(at + 1);
  return `${user}@${domain}`;
}

/** Extracts digits from a phone-based JID or raw phone string. */
export function phoneFromJid(value) {
  const norm = normalizeWhatsAppJid(value);
  if (!norm) return '';
  const userPart = norm.split('@')[0];
  return userPart.replace(/\D+/g, '');
}

/** Unwraps Baileys message envelopes (deviceSentMessage, ephemeral, viewOnce, edited, docWithCaption). */
export function unwrapMessage(message) {
  let m = message;
  for (let depth = 0; depth < 6 && m && typeof m === 'object'; depth++) {
    const next = m.deviceSentMessage?.message
      || m.ephemeralMessage?.message
      || m.viewOnceMessage?.message
      || m.viewOnceMessageV2?.message
      || m.viewOnceMessageV2Extension?.message
      || m.documentWithCaptionMessage?.message
      || m.editedMessage?.message?.protocolMessage?.editedMessage;
    if (!next || typeof next !== 'object') break;
    m = next;
  }
  return m && typeof m === 'object' ? m : null;
}

/** Extracts audio / voice-note metadata from a WhatsApp message, or null. */
export function extractAudioMessage(message) {
  const m = unwrapMessage(message);
  if (!m || !m.audioMessage || typeof m.audioMessage !== 'object') return null;
  const a = m.audioMessage;
  const seconds = Number(a.seconds ?? 0);
  const mimetype = typeof a.mimetype === 'string' && a.mimetype.trim()
    ? a.mimetype.trim()
    : 'audio/ogg; codecs=opus';
  return {
    ptt: Boolean(a.ptt),
    mimetype,
    seconds: Number.isFinite(seconds) ? seconds : 0,
    contextInfo: a.contextInfo || null,
  };
}

/** Extracts plain text from supported WhatsApp message shapes. */
export function extractMessageText(message) {
  const m = unwrapMessage(message);
  if (!m) return '';
  const text = m.conversation
    || m.extendedTextMessage?.text
    || m.imageMessage?.caption
    || m.videoMessage?.caption
    || m.documentMessage?.caption
    || m.buttonsResponseMessage?.selectedDisplayText
    || m.listResponseMessage?.title
    || '';
  return typeof text === 'string' ? text.trim() : '';
}

/** True when the message carries a photo (with or without a caption). */
export function hasInboundImage(message) {
  return Boolean(unwrapMessage(message)?.imageMessage);
}

/** Extracts the stanzaId of the quoted message (swipe-to-reply), or null. */
export function extractQuotedMessageId(message) {
  const m = unwrapMessage(message);
  if (!m) return null;
  const ctx = m.extendedTextMessage?.contextInfo
    || m.imageMessage?.contextInfo
    || m.videoMessage?.contextInfo
    || m.documentMessage?.contextInfo
    || m.audioMessage?.contextInfo
    || null;
  const id = ctx?.stanzaId;
  return typeof id === 'string' && id.trim() ? id.trim() : null;
}

/**
 * Decides whether a Baileys `messages.upsert` item should be forwarded to Agent Father.
 * Prevents echo loops, broadcast/group leakage, stale history replay, and unauthorized senders.
 */
export function classifyInboundWhatsAppMessage({
  msg,
  upsertType,
  ownJid,
  ownLid,
  accessMode = 'self_chat',
  allowedUsers = [],
  recentlySentIds = null,
  seenMessageIds = null,
  minTimestampSec = 0,
}) {
  if (!msg?.key || !msg.message) {
    return { accept: false, reason: 'empty_message' };
  }
  if (upsertType !== 'notify' && upsertType !== 'append') {
    return { accept: false, reason: 'unsupported_upsert_type' };
  }

  const msgId = String(msg.key.id ?? '');
  if (msgId && seenMessageIds?.has(msgId)) {
    return { accept: false, reason: 'duplicate' };
  }
  if (msgId && recentlySentIds?.has(msgId)) {
    return { accept: false, reason: 'echo_id' };
  }

  const rawChatId = String(msg.key.remoteJid ?? '');
  const chatId = normalizeWhatsAppJid(rawChatId);
  if (!chatId || chatId === 'status@broadcast' || chatId.endsWith('@broadcast') || chatId.endsWith('@newsletter')) {
    return { accept: false, reason: 'broadcast' };
  }
  if (chatId.endsWith('@g.us')) {
    return { accept: false, reason: 'group_ignored' };
  }

  const ts = Number(msg.messageTimestamp ?? 0);
  if (minTimestampSec > 0 && ts > 0 && ts < minTimestampSec) {
    return { accept: false, reason: 'stale_history' };
  }

  const text = extractMessageText(msg.message);
  const audioInfo = text ? null : extractAudioMessage(msg.message);
  const hasImage = hasInboundImage(msg.message);
  if (!text && !audioInfo && !hasImage) {
    return { accept: false, reason: 'no_text' };
  }
  if (audioInfo && audioInfo.seconds > 300) {
    return { accept: false, reason: 'audio_too_long' };
  }
  if (text && msg.key.fromMe && (text.startsWith(SELF_CHAT_REPLY_PREFIX.trimEnd()) || AGENT_SELF_REPLY_RE.test(text))) {
    return { accept: false, reason: 'echo_prefix' };
  }

  const quotedId = extractQuotedMessageId(msg.message);
  const normOwnJid = normalizeWhatsAppJid(ownJid);
  const normOwnLid = normalizeWhatsAppJid(ownLid);
  const ownPhone = phoneFromJid(normOwnJid);
  const chatUser = chatId.split('@')[0];
  const ownLidUser = normOwnLid ? normOwnLid.split('@')[0] : '';

  const altJid = normalizeWhatsAppJid(msg.key.remoteJidAlt || msg.key.participantAlt || '');
  const altChatId = altJid.endsWith('@s.whatsapp.net') ? altJid : '';
  const senderJid = normalizeWhatsAppJid(msg.key.participant || rawChatId);
  const resolvedSender = altChatId || senderJid;
  const senderPhone = phoneFromJid(resolvedSender);
  const chatPartnerPhone = altChatId ? phoneFromJid(altChatId) : phoneFromJid(chatId);

  // Check the chat partner JID (never `participant` alone, which could be our own JID in an outbound DM).
  const isSelfChat = Boolean(
    msg.key.fromMe && (
      (ownPhone && (chatUser === ownPhone || chatPartnerPhone === ownPhone))
      || (ownLidUser && chatUser === ownLidUser)
    )
  );

  if (msg.key.fromMe && !isSelfChat) {
    // Outbound message the owner sent to another human contact: never hijack it.
    return { accept: false, reason: 'from_me_other_chat' };
  }

  if (accessMode === 'self_chat') {
    if (!isSelfChat) {
      // Not for Agent Father, but the chat may be talking to an agent (shared number).
      return {
        accept: false,
        reason: 'not_self_chat',
        candidate: { chatId, altChatId, senderId: senderPhone || chatUser, isSelfChat: false, text, quotedId, isAudio: Boolean(audioInfo), audioInfo, hasImage },
      };
    }
    return {
      accept: true,
      chatId,
      altChatId,
      senderId: ownPhone || senderPhone || chatUser,
      isSelfChat: true,
      text,
      quotedId,
      isAudio: Boolean(audioInfo),
      audioInfo,
      hasImage,
    };
  }

  if (accessMode === 'allowlist') {
    if (isSelfChat) {
      return { accept: true, chatId, altChatId, senderId: ownPhone || senderPhone || chatUser, isSelfChat: true, text, quotedId, isAudio: Boolean(audioInfo), audioInfo, hasImage };
    }
    const allowedSet = new Set((allowedUsers || []).map((x) => String(x).replace(/\D+/g, '')).filter(Boolean));
    if (!senderPhone || !allowedSet.has(senderPhone)) {
      return {
        accept: false,
        reason: 'not_in_allowlist',
        candidate: { chatId, altChatId, senderId: senderPhone || chatUser, isSelfChat: false, text, quotedId, isAudio: Boolean(audioInfo), audioInfo, hasImage },
      };
    }
    return { accept: true, chatId, altChatId, senderId: senderPhone, isSelfChat: false, text, quotedId, isAudio: Boolean(audioInfo), audioInfo, hasImage };
  }

  if (accessMode === 'open') {
    return {
      accept: true,
      chatId,
      altChatId,
      senderId: senderPhone || chatUser,
      isSelfChat,
      text,
      quotedId,
      isAudio: Boolean(audioInfo),
      audioInfo,
      hasImage,
    };
  }

  return { accept: false, reason: 'unknown_mode' };
}
