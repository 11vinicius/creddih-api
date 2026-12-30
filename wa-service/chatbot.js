const fs = require("fs");
const http = require("http");
const qrcode = require("qrcode");
const qrcodeTerminal = require("qrcode-terminal");
const { Client, LocalAuth } = require("whatsapp-web.js");

const PORT = Number(process.env.WA_SERVICE_PORT || 3001);
const HOST = process.env.WA_SERVICE_HOST || "127.0.0.1";

const TEMPO_RESET = 1000 * 60 * 10; // 10 minutos
const delay = (ms) => new Promise((res) => setTimeout(res, ms));

// sessionKey -> { key, client, status, qr, qrDataUrl, error, starting, atendidos: Map }
const sessions = new Map();

function resolveChromeExecutable() {
  if (process.env.CHROME_PATH && fs.existsSync(process.env.CHROME_PATH)) {
    return process.env.CHROME_PATH;
  }
  const macChrome = "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome";
  if (process.platform === "darwin" && fs.existsSync(macChrome)) {
    return macChrome;
  }
  return undefined;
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
    record.error = String(reason || "Desconectado");
    console.log(`⚠️ [${sessionKey}] Desconectado:`, reason);
  });

  client.on("message", async (msg) => {
    try {
      if (
        msg.fromMe ||
        msg.from === "status@broadcast" ||
        msg.from.endsWith("@g.us")
      ) {
        return;
      }

      const chat = await msg.getChat();
      const contact = await msg.getContact();
      const numeroRaw = msg.from;
      const nomeContato = contact.pushname || contact.name || "Cliente";
      const celular = contact.number || numeroRaw.replace(/\D/g, "");
      const chaveAtendimento = celular || numeroRaw;

      const texto = (msg.body || "").trim().toLowerCase();
      const agora = Date.now();
      const ultimo = record.atendidos.get(chaveAtendimento);
      const primeiraInteracao = !ultimo || agora - ultimo > TEMPO_RESET;

      const typing = async (tempo = 1500) => {
        await chat.sendStateTyping();
        await delay(tempo);
      };

      const data = new Date();
      const hora = data.getHours();
      const minuto = data.getMinutes();
      const aberto =
        (hora === 18 && minuto >= 30) || (hora > 18 && hora <= 23);

      // Fora do horário
      if (!aberto && primeiraInteracao) {
        record.atendidos.set(chaveAtendimento, agora);
        await typing();
        await client.sendMessage(
          numeroRaw,
          `
🍕 *JET PIZZA DELIVERY*

😄 Olá, *${nomeContato}*!

No momento estamos fechados.

🕐 Abrimos às *18:30*.

🔥 Já já estaremos com pizzas quentinhas!

👉 Enquanto isso, acompanha a gente no Instagram:
https://www.instagram.com/_viniciuslemes/

👀 Postamos promoções e novidades por lá!

Segura a fome aí 😅🍕
          `.trim()
        );
        return;
      }

      // Mensagem inicial dentro do horário
      if (
        /^(menu|oi|olá|ola|bom dia|boa tarde|boa noite)$/i.test(texto) &&
        primeiraInteracao
      ) {
        record.atendidos.set(chaveAtendimento, agora);
        await typing();

        let saudacao = "Olá";
        if (hora >= 5 && hora < 12) saudacao = "Bom dia";
        else if (hora < 18) saudacao = "Boa tarde";
        else saudacao = "Boa noite";

        await client.sendMessage(
          numeroRaw,
          `
🍕 *JET PIZZA DELIVERY*

${saudacao}, *${nomeContato}*! 👋

😄 Bem-vindo!

🔥 Pizzas quentinhas
🧀 Recheio caprichado
🚀 Entrega rápida

📋 Cardápio:
👉 https://jetpizzadelivery.com.br/

💥 Fica de olho no status 👀

Se quiser pedir, só mandar aqui 😉
          `.trim()
        );
        return;
      }

      // Confirmação de pedido (sem persistência/fila)
      if (texto.includes("total") && texto.includes("pedido")) {
        await typing();

        await client.sendMessage(
          numeroRaw,
          `
🧾 *PEDIDO CONFIRMADO!*

🍕 Perfeito, *${nomeContato}*! Seu pedido foi recebido com sucesso!

🚀 Já estamos preparando tudo com muito capricho
🔥 Sua pizza sai quentinha direto do forno

⏱ *Tempo médio de preparo e entrega: 60 a 90 minutos*

🙏 Obrigado pela preferência!

📲 Aproveita e segue a gente no Instagram pra não perder promoções:
👉 https://www.instagram.com/_viniciuslemes/

💥 Sempre postamos ofertas exclusivas por lá 👀
          `.trim()
        );
      }
    } catch (err) {
      console.error(`❌ [${sessionKey}] Erro no processamento da mensagem:`, err);
    }
  });
}

function buildClient(sessionKey) {
  const executablePath = resolveChromeExecutable();
  return new Client({
    authStrategy: new LocalAuth({ clientId: sessionKey }),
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
    atendidos: new Map(),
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

  // Aguarda brevemente o primeiro QR ou conexão (até ~6s) para responder já com QR se disponível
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
  res.writeHead(statusCode, { "Content-Type": "application/json; charset=utf-8" });
  res.end(JSON.stringify(payload));
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url || "/", `http://${HOST}:${PORT}`);
  const match = url.pathname.match(/^\/sessions\/([^/]+)\/(connect|status|logout)$/);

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
    sendJson(res, 200, { session_key: sessionKey, status: "disconnected" });
    return;
  }

  sendJson(res, 405, { error: "Método não permitido." });
});

// Limpeza periódica de entradas antigas no Map de atendidos
setInterval(() => {
  const agora = Date.now();
  for (const record of sessions.values()) {
    for (const [chave, ts] of record.atendidos.entries()) {
      if (agora - ts > TEMPO_RESET * 2) {
        record.atendidos.delete(chave);
      }
    }
  }
}, 1000 * 60 * 5);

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