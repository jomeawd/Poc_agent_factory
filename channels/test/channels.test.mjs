import test from 'node:test';
import assert from 'node:assert/strict';
import { validateChannelsEnv, verifyToken } from '../src/config.mjs';
import {
  chunkText,
  formatPendingQuestionForWhatsApp,
  formatProposalForWhatsApp,
  isApprovalText,
  isBotTokenLike,
  isRejectionText,
  markdownToTelegramHtml,
  markdownToWhatsApp,
  redactSecrets,
} from '../src/format.mjs';
import { classifyInboundWhatsAppMessage, SELF_CHAT_REPLY_PREFIX } from '../src/whatsapp_gate.mjs';

test('config validation rejects weak/missing tokens and accepts strong config', () => {
  const bad = validateChannelsEnv({
    CHANNELS_TOKEN: 'changeme',
    API_URL: 'not-a-url',
    BROKER_URL: 'ftp://broker:8100',
    CHANNELS_PORT: '99999',
  });
  assert.equal(bad.length, 4);
  assert.ok(!bad.join(' ').includes('changeme'));

  const sampleToken = 'a'.repeat(32);
  const good = validateChannelsEnv({
    CHANNELS_TOKEN: sampleToken,
    API_URL: 'http://api:8000',
    BROKER_URL: 'http://broker:8100',
    CHANNELS_PORT: '8200',
  });
  assert.deepEqual(good, []);

  assert.equal(verifyToken(sampleToken, sampleToken), true);
  assert.equal(verifyToken(sampleToken, 'wrong'), false);
  assert.equal(verifyToken('short', 'short'), false);
});

test('formatting, token detection, and secret redaction', () => {
  const fakeBot = '123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdef1234';
  assert.equal(isBotTokenLike(fakeBot), true);
  assert.equal(isBotTokenLike('hello world'), false);
  assert.ok(!redactSecrets(`tok=${fakeBot} key=sk-ant-api03-1234567890abcdefghij`, ['secret-chan-token-1234']).includes('ABCDEFGHIJKLMNOPQRSTUVWXYZ'));

  const html = markdownToTelegramHtml('## Title\nHello **world** and `code <1>`');
  assert.ok(html.includes('<b>Title</b>'));
  assert.ok(html.includes('<b>world</b>'));
  assert.ok(html.includes('<code>code &lt;1&gt;</code>'));

  const wa = markdownToWhatsApp('### Status\n**Nova** is [online](https://t.me/nova_bot)');
  assert.ok(wa.includes('*Status*'));
  assert.ok(wa.includes('*Nova*'));
  assert.ok(wa.includes('online (https://t.me/nova_bot)'));

  const chunks = chunkText('line1\n'.repeat(1000), 500);
  assert.ok(chunks.length > 1);
  assert.ok(chunks.every((c) => c.length <= 500));

  const pqText = formatPendingQuestionForWhatsApp({
    questions: [{
      question: 'Which runtime?',
      options: [{ label: 'OpenClaw', description: 'Recommended', recommended: true }],
    }],
  });
  assert.ok(pqText.includes('1. *OpenClaw* ⭐ (Recommended)'));

  const propText = formatProposalForWhatsApp({
    action_type: 'switch',
    title: 'Turn Off: Nova',
    summary: 'Turn off Nova',
  });
  assert.ok(propText.includes('Reply *approve*'));

  assert.equal(isApprovalText('approve'), true);
  assert.equal(isApprovalText('موافق'), true);
  assert.equal(isRejectionText('dismiss'), true);
  assert.equal(isRejectionText('رفض'), true);
});

test('WhatsApp message gate enforces self-chat, allowlist, echo-guard, and group/history filtering', () => {
  const base = {
    upsertType: 'append',
    ownJid: '201012345678:4@s.whatsapp.net',
    ownLid: '99887766554433:4@lid',
    accessMode: 'self_chat',
    allowedUsers: [],
    recentlySentIds: new Set(['sent-1']),
    seenMessageIds: new Set(['seen-1']),
    minTimestampSec: 1700000000,
  };

  // Self-chat via phone JID
  const selfPn = classifyInboundWhatsAppMessage({
    ...base,
    msg: { key: { id: 'm1', fromMe: true, remoteJid: '201012345678@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: 'list agents' } },
  });
  assert.equal(selfPn.accept, true);
  assert.equal(selfPn.isSelfChat, true);

  // Self-chat via LID
  const selfLid = classifyInboundWhatsAppMessage({
    ...base,
    msg: { key: { id: 'm2', fromMe: true, remoteJid: '99887766554433@lid' }, messageTimestamp: 1700000010, message: { extendedTextMessage: { text: 'status' } } },
  });
  assert.equal(selfLid.accept, true);

  // Outbound message sent by owner to another contact MUST be ignored
  const toFriend = classifyInboundWhatsAppMessage({
    ...base,
    msg: { key: { id: 'm3', fromMe: true, remoteJid: '201099999999@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: 'hey bro' } },
  });
  assert.equal(toFriend.accept, false);
  assert.equal(toFriend.reason, 'from_me_other_chat');

  // Stranger DM in self_chat mode MUST be ignored
  const strangerDm = classifyInboundWhatsAppMessage({
    ...base,
    upsertType: 'notify',
    msg: { key: { id: 'm4', fromMe: false, remoteJid: '201099999999@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: 'hack' } },
  });
  assert.equal(strangerDm.accept, false);
  assert.equal(strangerDm.reason, 'not_self_chat');

  // Echo by ID or reply prefix MUST be ignored
  assert.equal(classifyInboundWhatsAppMessage({
    ...base,
    msg: { key: { id: 'sent-1', fromMe: true, remoteJid: '201012345678@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: 'hi' } },
  }).reason, 'echo_id');
  assert.equal(classifyInboundWhatsAppMessage({
    ...base,
    msg: { key: { id: 'm5', fromMe: true, remoteJid: '201012345678@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: `${SELF_CHAT_REPLY_PREFIX}reply` } },
  }).reason, 'echo_prefix');

  // Group and broadcast and stale history MUST be ignored
  assert.equal(classifyInboundWhatsAppMessage({
    ...base,
    upsertType: 'notify',
    accessMode: 'open',
    msg: { key: { id: 'm6', fromMe: false, remoteJid: '120363000@g.us', participant: '201099999999@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: 'hi' } },
  }).reason, 'group_ignored');
  assert.equal(classifyInboundWhatsAppMessage({
    ...base,
    msg: { key: { id: 'm7', fromMe: true, remoteJid: '201012345678@s.whatsapp.net' }, messageTimestamp: 1699999000, message: { conversation: 'old' } },
  }).reason, 'stale_history');

  // Allowlist mode resolves remoteJidAlt PN twin for LID DMs
  const allowedAlt = classifyInboundWhatsAppMessage({
    ...base,
    upsertType: 'notify',
    accessMode: 'allowlist',
    allowedUsers: ['201055566677'],
    msg: { key: { id: 'm8', fromMe: false, remoteJid: '1122334455@lid', remoteJidAlt: '201055566677@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: 'turn off nova' } },
  });
  assert.equal(allowedAlt.accept, true);
  assert.equal(allowedAlt.senderId, '201055566677');
});

test('agents on the shared WhatsApp number: codes, mentions, exit and the echo guard', async () => {
  const { parseAgentCode, stripAgentCode, parseAgentMention, isExitText, agentReplyPrefix, createAgentRouteStore } =
    await import('../src/wa_agents.mjs');

  assert.equal(parseAgentCode('Hi Nova! #1A2b3c4D'), '1a2b3c4d');
  assert.equal(parseAgentCode('#1a2b3c4d'), '1a2b3c4d');
  assert.equal(parseAgentCode('see #1a2b3c4d5 and #xyz'), null);
  assert.equal(parseAgentCode('price is 1a2b3c4d'), null);
  assert.equal(stripAgentCode('Hi Nova! #1a2b3c4d'), 'Hi Nova!');
  assert.equal(stripAgentCode('#1a2b3c4d'), '');

  assert.deepEqual(parseAgentMention('@Nova: what are your hours?'), { name: 'Nova', rest: 'what are your hours?' });
  assert.deepEqual(parseAgentMention('@Nova'), { name: 'Nova', rest: '' });
  assert.equal(parseAgentMention('hello @Nova'), null);

  for (const t of ['exit', 'EXIT', '#exit', '/quit', ' quitter ', 'sortir!']) assert.equal(isExitText(t), true, t);
  for (const t of ['exit the building', 'how do I exit?', 'stop']) assert.equal(isExitText(t), false, t);

  // A stranger with an agent code is not accepted for Agent Father but exposes a routing candidate.
  const base = { upsertType: 'notify', ownJid: '201012345678:3@s.whatsapp.net', ownLid: '', accessMode: 'self_chat', minTimestampSec: 0 };
  const customer = classifyInboundWhatsAppMessage({
    ...base,
    msg: { key: { id: 'c1', fromMe: false, remoteJid: '33612345678@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: 'Hi Nova! #1a2b3c4d' } },
  });
  assert.equal(customer.accept, false);
  assert.equal(customer.candidate.chatId, '33612345678@s.whatsapp.net');
  assert.equal(customer.candidate.senderId, '33612345678');
  assert.equal(customer.candidate.text, 'Hi Nova! #1a2b3c4d');

  // An agent reply in the owner's self-chat is never fed back in.
  const echo = classifyInboundWhatsAppMessage({
    ...base,
    upsertType: 'append',
    msg: { key: { id: 'c2', fromMe: true, remoteJid: '201012345678@s.whatsapp.net' }, messageTimestamp: 1700000010, message: { conversation: `${agentReplyPrefix('Nova')}Hello!` } },
  });
  assert.equal(echo.reason, 'echo_prefix');

  // The chat → agent map survives a restart.
  const { mkdtempSync } = await import('node:fs');
  const { tmpdir } = await import('node:os');
  const { join } = await import('node:path');
  const dir = mkdtempSync(join(tmpdir(), 'wa-routes-'));
  const store = createAgentRouteStore(dir);
  store.set('chat-a', { agent_id: 'id-a', name: 'Nova' });
  assert.equal(createAgentRouteStore(dir).get('chat-a').name, 'Nova');
  store.delete('chat-a');
  assert.equal(createAgentRouteStore(dir).has('chat-a'), false);
});

test('WhatsApp hardening: deviceSentMessage unwrap, quoted replies, tables, commands, and self-chat guard', async () => {
  const { extractMessageText, extractQuotedMessageId } = await import('../src/whatsapp_gate.mjs');
  const { parseAgentFatherMention, parseAgentCommand, parseAgentMention } = await import('../src/wa_agents.mjs');

  // deviceSentMessage (mobile phone self-chat) + nested ephemeral + quoted stanzaId
  const wrapped = {
    deviceSentMessage: {
      message: {
        ephemeralMessage: {
          message: {
            extendedTextMessage: {
              text: 'What are the prices?',
              contextInfo: { stanzaId: 'MSG-NOVA-42' },
            },
          },
        },
      },
    },
  };
  assert.equal(extractMessageText(wrapped), 'What are the prices?');
  assert.equal(extractQuotedMessageId(wrapped), 'MSG-NOVA-42');

  // documentWithCaptionMessage unwrap
  assert.equal(extractMessageText({
    documentWithCaptionMessage: { message: { documentMessage: { caption: 'see #1a2b3c4d' } } },
  }), 'see #1a2b3c4d');

  // Outbound DM to a friend MUST NOT be treated as self-chat even when participant matches ownJid
  const outboundToFriend = classifyInboundWhatsAppMessage({
    upsertType: 'append',
    ownJid: '201012345678:1@s.whatsapp.net',
    ownLid: '99887766554433:1@lid',
    accessMode: 'self_chat',
    minTimestampSec: 0,
    msg: {
      key: {
        id: 'dm-1',
        fromMe: true,
        remoteJid: '201099999999@s.whatsapp.net',
        participant: '201012345678@s.whatsapp.net',
      },
      messageTimestamp: 1700000010,
      message: { conversation: 'private message' },
    },
  });
  assert.equal(outboundToFriend.accept, false);
  assert.equal(outboundToFriend.reason, 'from_me_other_chat');

  // @AgentFather mention and slash commands
  assert.deepEqual(parseAgentFatherMention('@AgentFather: list agents'), { rest: 'list agents' });
  assert.deepEqual(parseAgentFatherMention('@father'), { rest: '' });
  assert.equal(parseAgentMention('@AgentFather: hi'), null);
  assert.deepEqual(parseAgentCommand('/new'), { cmd: 'new', arg: '' });
  assert.deepEqual(parseAgentCommand('/status'), { cmd: 'status', arg: '' });
  assert.deepEqual(parseAgentCommand('/agents'), { cmd: 'agents', arg: '' });
  assert.equal(parseAgentCommand('hello /world'), null);

  // Markdown table -> WhatsApp bullet cards + strikethrough (code blocks untouched)
  const tbl = markdownToWhatsApp([
    '| Room | Price |',
    '| --- | --- |',
    '| Deluxe | $150 |',
    '| Suite | $280 |',
    '',
    'Old ~~$200~~ `|keep|raw|`',
  ].join('\n'));
  assert.ok(tbl.includes('• *Deluxe* — Price: $150'));
  assert.ok(tbl.includes('• *Suite* — Price: $280'));
  assert.ok(tbl.includes('~$200~'));
  assert.ok(tbl.includes('`|keep|raw|`'));
});

test('WhatsApp multi-agent isolation: parallel target lanes, LID/PN aliasing, epochs, and quoted targets', async () => {
  const { createKeyedWorkQueue, createAgentRouteStore } = await import('../src/wa_agents.mjs');
  const { mkdtempSync, writeFileSync } = await import('node:fs');
  const { tmpdir } = await import('node:os');
  const { join } = await import('node:path');

  // 1. Different agents for the SAME user run concurrently; same agent stays strictly FIFO.
  const queue = createKeyedWorkQueue();
  const order = [];
  let releaseA;
  const gateA = new Promise((r) => { releaseA = r; });
  const a1 = queue.enqueueTarget('chat1', 'agent:A', async () => {
    order.push('A1-start');
    await gateA;
    order.push('A1-end');
  });
  const a2 = queue.enqueueTarget('chat1', 'agent:A', async () => {
    order.push('A2-start');
    order.push('A2-end');
  });
  const b1 = queue.enqueueTarget('chat1', 'agent:B', async () => {
    order.push('B1-start');
    order.push('B1-end');
  });
  await b1;
  assert.equal(order.includes('B1-end'), true);
  assert.equal(order.includes('A1-end'), false, 'Agent B finishes while Agent A is still running');
  assert.equal(order.includes('A2-start'), false, 'A2 waits strictly behind A1');
  assert.equal(queue.activeCount('chat1'), 2);
  releaseA();
  await Promise.all([a1, a2]);
  assert.deepEqual(order.slice(order.indexOf('A1-end')), ['A1-end', 'A2-start', 'A2-end']);
  assert.equal(queue.activeCount('chat1'), 0);

  // 2. Store migrates legacy v1 file, unifies LID/PN aliases, tracks epochs, multi-agent, and quoted targets.
  const dir = mkdtempSync(join(tmpdir(), 'wa-v2-'));
  writeFileSync(join(dir, 'whatsapp-agent-routes.json'), JSON.stringify({
    '11223344@lid': { agent_id: 'id-nova', name: 'Nova', at: 1 },
  }));
  const store = createAgentRouteStore(dir);
  assert.equal(store.get('11223344@lid').name, 'Nova');
  assert.equal(store.bumpEpoch('11223344@lid', 'id-nova'), 'r1');
  store.recordTarget('11223344@lid', 'agent:id-nova');
  store.recordTarget('11223344@lid', 'agent:id-sam');
  store.rememberMessageTarget('sent-msg-1', { kind: 'agent', agent_id: 'id-nova', name: 'Nova' });
  store.rememberMessageTarget('sent-msg-2', { kind: 'af' });

  // Bind LID → PN alias: route, epoch, and multi-agent state all move seamlessly!
  const canon = store.setAlias('11223344@lid', '201055566677@s.whatsapp.net');
  assert.equal(canon, '201055566677@s.whatsapp.net');
  assert.equal(store.get('11223344@lid').agent_id, 'id-nova');
  assert.equal(store.get('201055566677@s.whatsapp.net').agent_id, 'id-nova');
  assert.equal(store.getEpoch('201055566677@s.whatsapp.net', 'id-nova'), 'r1');
  assert.equal(store.isMultiAgent('201055566677@s.whatsapp.net'), true);
  assert.deepEqual(store.getMessageTarget('sent-msg-1'), { kind: 'agent', agent_id: 'id-nova', name: 'Nova' });
  assert.deepEqual(store.getMessageTarget('sent-msg-2'), { kind: 'af' });

  // Reload from disk confirms persistence
  store.flush();
  const reloaded = createAgentRouteStore(dir);
  assert.equal(reloaded.get('11223344@lid').name, 'Nova');
  assert.equal(reloaded.getEpoch('11223344@lid', 'id-nova'), 'r1');
  assert.equal(reloaded.isMultiAgent('201055566677@s.whatsapp.net'), true);
  assert.equal(reloaded.getMessageTarget('sent-msg-1').agent_id, 'id-nova');
});

test('WhatsApp voice notes are accepted cleanly with echo, length, and isolation guards', () => {
  const voiceMsg = (overrides = {}) => ({
    key: {
      id: 'wa-voice-1',
      remoteJid: '201099988877@s.whatsapp.net',
      fromMe: false,
      ...(overrides.key || {}),
    },
    messageTimestamp: 1700000100,
    message: overrides.message || {
      audioMessage: { ptt: true, mimetype: 'audio/ogg; codecs=opus', seconds: 12 },
    },
  });

  // External customer in self_chat mode gets candidate with isAudio=true (cannot reach Agent Father)
  const ext = classifyInboundWhatsAppMessage({
    msg: voiceMsg(),
    upsertType: 'notify',
    ownJid: '201000000001@s.whatsapp.net',
    ownLid: '',
    accessMode: 'self_chat',
  });
  assert.equal(ext.accept, false);
  assert.equal(ext.reason, 'not_self_chat');
  assert.equal(ext.candidate.isAudio, true);
  assert.equal(ext.candidate.audioInfo.ptt, true);
  assert.equal(ext.candidate.audioInfo.mimetype, 'audio/ogg; codecs=opus');

  // Owner self-chat voice note is accepted directly
  const selfVoice = classifyInboundWhatsAppMessage({
    msg: voiceMsg({ key: { remoteJid: '201000000001@s.whatsapp.net', fromMe: true } }),
    upsertType: 'notify',
    ownJid: '201000000001@s.whatsapp.net',
    ownLid: '',
    accessMode: 'self_chat',
  });
  assert.equal(selfVoice.accept, true);
  assert.equal(selfVoice.isSelfChat, true);
  assert.equal(selfVoice.isAudio, true);

  // Voice notes longer than 5 minutes are rejected cleanly
  const tooLong = classifyInboundWhatsAppMessage({
    msg: voiceMsg({ message: { audioMessage: { ptt: true, seconds: 301 } } }),
    upsertType: 'notify',
    ownJid: '201000000001@s.whatsapp.net',
    ownLid: '',
    accessMode: 'open',
  });
  assert.equal(tooLong.accept, false);
  assert.equal(tooLong.reason, 'audio_too_long');

  // Ephemeral-wrapped voice note with quoted reply preserves stanzaId
  const quotedVoice = classifyInboundWhatsAppMessage({
    msg: voiceMsg({
      message: {
        ephemeralMessage: {
          message: {
            audioMessage: {
              ptt: true,
              mimetype: 'audio/ogg; codecs=opus',
              seconds: 5,
              contextInfo: { stanzaId: 'sent-msg-1' },
            },
          },
        },
      },
    }),
    upsertType: 'notify',
    ownJid: '201000000001@s.whatsapp.net',
    ownLid: '',
    accessMode: 'open',
  });
  assert.equal(quotedVoice.accept, true);
  assert.equal(quotedVoice.isAudio, true);
  assert.equal(quotedVoice.quotedId, 'sent-msg-1');
});

test('WhatsApp gate lets photos through for agents, with or without a caption', () => {
  const base = {
    upsertType: 'notify',
    ownJid: '201012345678:4@s.whatsapp.net',
    ownLid: '',
    accessMode: 'self_chat',
    allowedUsers: [],
    recentlySentIds: new Set(),
    seenMessageIds: new Set(),
    minTimestampSec: 0,
  };
  const key = { id: 'p1', fromMe: false, remoteJid: '201099999999@s.whatsapp.net' };
  const bare = classifyInboundWhatsAppMessage({ ...base, msg: { key, messageTimestamp: 1700000010, message: { imageMessage: { mimetype: 'image/jpeg' } } } });
  assert.equal(bare.reason, 'not_self_chat', 'a photo without caption is no longer dropped as "no_text"');
  assert.equal(bare.candidate.hasImage, true);
  assert.equal(bare.candidate.text, '');
  const captioned = classifyInboundWhatsAppMessage({ ...base, msg: { key: { ...key, id: 'p2' }, messageTimestamp: 1700000010, message: { imageMessage: { mimetype: 'image/jpeg', caption: 'what is this?' } } } });
  assert.equal(captioned.candidate.text, 'what is this?');
  assert.equal(captioned.candidate.hasImage, true);
  const textOnly = classifyInboundWhatsAppMessage({ ...base, msg: { key: { ...key, id: 'p3' }, messageTimestamp: 1700000010, message: { conversation: 'hi' } } });
  assert.equal(textOnly.candidate.hasImage, false);
  const nothing = classifyInboundWhatsAppMessage({ ...base, msg: { key: { ...key, id: 'p4' }, messageTimestamp: 1700000010, message: { stickerMessage: {} } } });
  assert.equal(nothing.reason, 'no_text');
});
