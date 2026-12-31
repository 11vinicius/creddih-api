const fs = require("fs");
const path = require("path");
const http = require("http");
const qrcode = require("qrcode");
const qrcodeTerminal = require("qrcode-terminal");
const { Client, LocalAuth } = require("whatsapp-web.js");

const PORT = Number(process.env.WA_SERVICE_PORT || 3001);
const HOST = process.env.WA_SERVICE_HOST || "127.0.0.1";
const AUTH_DATA_PATH =
  process.env.WWEBJS_AUTH_PATH || path.join(process.cwd(), ".wwebjs_auth");

const delay = (ms) => new Promise((res) => setTimeout(res, ms));

// sessionKey -> { key, client, status, qr, qrDataUrl, error, starting, readyAt }
const sessions = new Map();

function resolveChromeExecutable() {
  if (process.env.CHROME_PATH && fs.existsSync(process.env.CHROME_PATH)) {
    return process.env.CHROME_PATH;
  }
  const macChrome =
    "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome";
  if (process.platform === "darwin" && fs.existsSync(macChrome)) {
    return macChrome;
  }
  return undefined;
}

function clearSessionAuthDir(sessionKey) {
  const candidates = [
    path.join(AUTH_DATA_PATH, `session-${sessionKey}`),
    path.join(AUTH_DATA_PATH, sessionKey),
  ];

  for (const dir of candidates) {
    try {
      if (fs.existsSync(dir)) {
        fs.rmSync(dir, { recursive: true, force: true });
      }
    } catch (err) {
      console.warn(
        `⚠️ [${sessionKey}] Falha ao limpar auth em ${dir}:`,
        err.message
      );
    }
  }
}

function attachClientEvents(record, client) {
  const sessionKey = record.key;

  client.on("qr", async (qr) => {
    record.qr = qr;
    record.status = "qr";
    record.error = null;
    try {
      record.qrDataUrl = await qrcode.toDataURL(qr);
    } catch (err) {
      record.error = `Falha ao gerar QR Data URL: ${err.message}`;
    }
    console.log(`📲 [${sessionKey}] QR Code atualizado:`);
    qrcodeTerminal.generate(qr, { small: true });
  });

  client.on("ready", () => {
    record.status = "connected";
    record.qr = null;
    record.qrDataUrl = null;
    record.error = null;
    record.starting = false;
    record.readyAt = Math.floor(Date.now() / 1000);
    console.log(`✅ [${sessionKey}] WhatsApp conectado!`);
  });

  client.on("authenticated", () => {
    record.error = null;
    console.log(`🔐 [${sessionKey}] Sessão autenticada.`);
  });

  client.on("auth_failure", (msg) => {
    record.status = "disconnected";
    record.starting = false;
    record.error = `Falha de autenticação: ${msg}`;
    console.error(`❌ [${sessionKey}] auth_failure:`, msg);
  });

  client.on("disconnected", (reason) => {
    record.status = "disconnected";
    record.qr = null;
    record.qrDataUrl = null;
    record.starting = false;
    record.readyAt = 0;
    record.error = String(reason || "Desconectado");
    console.log(`⚠️ [${sessionKey}] Desconectado:`, reason);
  });

  client.on("message", async () => {
    // Sem resposta automática: envios ocorrem apenas via POST /sessions/:sessionKey/send
  });
}

function buildClient(sessionKey) {
  const executablePath = resolveChromeExecutable();
  return new Client({
    authStrategy: new LocalAuth({
      clientId: sessionKey,
      dataPath: AUTH_DATA_PATH,
    }),
    authTimeoutMs: 120000,
    qrMaxRetries: 5,
    webVersionCache: {
      type: "remote",
      remotePath:
        "https://raw.githubusercontent.com/wppconnect-team/wa-version/main/html/2.2412.54.html",
    },
    puppeteer: {
      headless: true,
      timeout: 120000,
      protocolTimeout: 120000,
      ...(executablePath ? { executablePath } : {}),
      args: [
        "--no-sandbox",
        "--disable-setuid-sandbox",
        "--disable-dev-shm-usage",
        "--disable-gpu",
        "--disable-blink-features=AutomationControlled",
      ],
    },
  });
}

function createSessionRecord(sessionKey) {
  const record = {
    key: sessionKey,
    client: null,
    status: "disconnected", // disconnected | starting | qr | connected
    qr: null,
    qrDataUrl: null,
    error: null,
    starting: false,
    readyAt: 0,
  };

  const client = buildClient(sessionKey);
  attachClientEvents(record, client);

  record.client = client;
  sessions.set(sessionKey, record);
  return record;
}

async function ensureSessionConnected(sessionKey) {
  let record = sessions.get(sessionKey);
  if (!record) {
    record = createSessionRecord(sessionKey);
  }

  if (record.status === "connected") {
    return record;
  }

  if (!record.starting) {
    record.starting = true;
    record.status = "starting";
    record.error = null;

    if (!record.client) {
      record.client = buildClient(sessionKey);
      attachClientEvents(record, record.client);
    }

    record.client.initialize().catch(async (err) => {
      record.starting = false;
      record.status = "disconnected";
      record.error = err?.message || "Falha ao inicializar sessão";
      console.error(`❌ [${sessionKey}] initialize error:`, err);

      try {
        await record.client.destroy();
      } catch (_) {}
      record.client = null;
    });
  }

  const deadline = Date.now() + 6000;
  while (Date.now() < deadline) {
    if (record.status === "connected" || record.qrDataUrl || record.error) {
      break;
    }
    await delay(350);
  }

  return record;
}

function serializeSession(record) {
  return {
    session_key: record.key,
    status: record.status,
    qr: record.qr,
    qr_data_url: record.qrDataUrl,
    error: record.error,
  };
}

function sendJson(res, statusCode, payload) {
  res.writeHead(statusCode, {
    "Content-Type": "application/json; charset=utf-8",
  });
  res.end(JSON.stringify(payload));
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url || "/", `http://${HOST}:${PORT}`);
  const match = url.pathname.match(
    /^\/sessions\/([^/]+)\/(connect|status|logout|send)$/
  );

  if (!match) {
    sendJson(res, 404, { error: "Rota não encontrada no wa-service." });
    return;
  }

  const sessionKey = decodeURIComponent(match[1]);
  const action = match[2];

  if (action === "connect" && req.method === "POST") {
    const record = await ensureSessionConnected(sessionKey);
    sendJson(res, 200, serializeSession(record));
    return;
  }

  if (action === "status" && req.method === "GET") {
    const record = sessions.get(sessionKey);
    if (!record) {
      sendJson(res, 200, {
        session_key: sessionKey,
        status: "disconnected",
        qr_data_url: null,
        error: null,
      });
      return;
    }
    sendJson(res, 200, serializeSession(record));
    return;
  }

  if (action === "logout" && req.method === "POST") {
    const record = sessions.get(sessionKey);
    if (record?.client) {
      try {
        await record.client.logout();
      } catch (_) {}
      try {
        await record.client.destroy();
      } catch (_) {}
    }
    sessions.delete(sessionKey);
    clearSessionAuthDir(sessionKey);
    sendJson(res, 200, { session_key: sessionKey, status: "disconnected" });
    return;
  }

  if (action === "send" && req.method === "POST") {
    const expectedToken = process.env.WA_SERVICE_TOKEN;
    if (expectedToken && req.headers["x-wa-token"] !== expectedToken) {
      sendJson(res, 401, { error: "UNAUTHORIZED" });
      return;
    }

    const record = sessions.get(sessionKey);
    if (!record || record.status !== "connected" || !record.client) {
      sendJson(res, 409, {
        error: "SESSION_NOT_CONNECTED",
        status: record?.status || "disconnected",
      });
      return;
    }

    let rawBody = "";
    for await (const chunk of req) rawBody += chunk;

    let payload = {};
    try {
      payload = JSON.parse(rawBody || "{}");
    } catch (_) {
      sendJson(res, 400, { error: "INVALID_JSON" });
      return;
    }

    const digits = String(payload.phone || "").replace(/\D/g, "");
    const normalized = digits.startsWith("55") ? digits : `55${digits}`;
    const message = String(payload.message || "").trim();

    if (!digits || !message) {
      sendJson(res, 422, { error: "PHONE_AND_MESSAGE_REQUIRED" });
      return;
    }

    try {
      const numberId = await record.client.getNumberId(normalized);
      if (!numberId?._serialized) {
        sendJson(res, 422, { error: "INVALID_WHATSAPP_NUMBER" });
        return;
      }

      const sent = await record.client.sendMessage(
        numberId._serialized,
        message
      );
      sendJson(res, 200, {
        ok: true,
        message_id: sent?.id?._serialized || null,
        chat_id: numberId._serialized,
      });
    } catch (err) {
      sendJson(res, 502, {
        error: "SEND_FAILED",
        detail: err?.message || "Falha ao enviar mensagem",
      });
    }
    return;
  }

  sendJson(res, 405, { error: "Método não permitido." });
});

async function shutdown() {
  for (const record of sessions.values()) {
    if (record?.client) {
      try {
        await record.client.destroy();
      } catch (_) {}
    }
  }
  server.close(() => process.exit(0));
}

process.on("SIGINT", shutdown);
process.on("SIGTERM", shutdown);

server.listen(PORT, HOST, () => {
  console.log(`🚀 wa-service ativo em http://${HOST}:${PORT}`);
});