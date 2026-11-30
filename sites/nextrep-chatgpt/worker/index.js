const tools = [
  {
    name: "get_current_training_programme",
    description:
      "Return the authenticated athlete's current NextRep programme with canonical exercise IDs.",
    inputSchema: {
      type: "object",
      properties: {},
      additionalProperties: false,
    },
  },
  {
    name: "submit_workout_session",
    description:
      "Save one completed workout in NextRep. Reuse the same idempotency key when retrying the same session.",
    inputSchema: {
      type: "object",
      properties: {
        idempotency_key: {
          type: "string",
          minLength: 8,
          maxLength: 100,
          description: "Stable unique key for this workout session.",
        },
        title: { type: "string", minLength: 5, maxLength: 255 },
        date: { type: "string", format: "date" },
        entries: {
          type: "array",
          minItems: 1,
          items: {
            type: "object",
            properties: {
              exercise_id: {
                type: "integer",
                minimum: 1,
                description: "Canonical NextRep exercise identifier.",
              },
              sets: { type: "integer", minimum: 1, maximum: 100 },
              reps: { type: "integer", minimum: 1, maximum: 1000 },
              weight: { type: "number", minimum: 0, maximum: 2000 },
              notes: { type: ["string", "null"], maxLength: 2000 },
            },
            required: ["exercise_id", "sets", "reps", "weight"],
            additionalProperties: false,
          },
        },
      },
      required: ["idempotency_key", "title", "date", "entries"],
      additionalProperties: false,
    },
  },
];

const page = `<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>NextRep · Gym Ralph</title>
    <style>
      :root { color-scheme: dark; font-family: Inter, ui-sans-serif, system-ui, sans-serif; background: #080b10; color: #f5f7fa; }
      * { box-sizing: border-box; }
      body { min-height: 100vh; margin: 0; background: radial-gradient(circle at 15% 15%, #192b2c 0, transparent 34rem), #080b10; }
      main { width: min(760px, calc(100% - 2rem)); margin: 0 auto; padding: 5rem 0; }
      .eyebrow { color: #77e3bd; font-size: .875rem; font-weight: 750; letter-spacing: .12em; text-transform: uppercase; }
      h1 { max-width: 12ch; margin: .8rem 0 1rem; font-size: clamp(2.7rem, 9vw, 5.5rem); line-height: .93; letter-spacing: -.055em; }
      .lede { max-width: 42rem; color: #b8c0cc; font-size: 1.15rem; line-height: 1.65; }
      section { margin-top: 3rem; padding: 1.5rem; border: 1px solid #26313b; border-radius: 1rem; background: rgba(14, 19, 25, .86); }
      h2 { margin: 0 0 1rem; font-size: 1rem; }
      .tool { display: grid; grid-template-columns: 1fr auto; gap: 1rem; padding: 1rem 0; border-top: 1px solid #26313b; }
      .tool:first-of-type { border-top: 0; }
      code { color: #d8e0ea; font-size: .9rem; overflow-wrap: anywhere; }
      .badge { align-self: start; padding: .35rem .6rem; border-radius: 999px; background: #183b31; color: #8af1ca; font-size: .75rem; font-weight: 700; }
      footer { margin-top: 2rem; color: #7e8996; font-size: .9rem; }
    </style>
  </head>
  <body>
    <main>
      <div class="eyebrow">Private training integration</div>
      <h1>Gym Ralph, meet NextRep.</h1>
      <p class="lede">This private plugin lets your ChatGPT coaching conversation read your programme and save completed sessions directly to NextRep—the authoritative training record.</p>
      <section>
        <h2>Plugin tools</h2>
        <div class="tool"><code>get_current_training_programme</code><span class="badge">Read</span></div>
        <div class="tool"><code>submit_workout_session</code><span class="badge">Write</span></div>
      </section>
      <footer>Access is limited by the Site and NextRep credentials configured for this deployment.</footer>
    </main>
  </body>
</html>`;

function json(data, status = 200) {
  return new Response(JSON.stringify(data), {
    status,
    headers: {
      "content-type": "application/json; charset=utf-8",
      "cache-control": "private, no-store",
    },
  });
}

function rpcResult(id, result) {
  return json({ jsonrpc: "2.0", id, result });
}

function rpcError(id, code, message, data) {
  return json({
    jsonrpc: "2.0",
    id,
    error: { code, message, ...(data === undefined ? {} : { data }) },
  });
}

function toolResult(value, isError = false) {
  return {
    content: [{ type: "text", text: JSON.stringify(value) }],
    structuredContent: value,
    ...(isError ? { isError: true } : {}),
  };
}

function configured(env) {
  return Boolean(env.NEXTREP_API_BASE_URL && env.NEXTREP_API_TOKEN);
}

async function nextRepRequest(env, path, init = {}) {
  if (!configured(env)) {
    throw new Error("NextRep connection is not configured yet.");
  }

  const base = env.NEXTREP_API_BASE_URL.replace(/\/$/, "");
  const response = await fetch(`${base}${path}`, {
    ...init,
    headers: {
      accept: "application/json",
      authorization: `Bearer ${env.NEXTREP_API_TOKEN}`,
      ...(init.body ? { "content-type": "application/json" } : {}),
    },
    signal: AbortSignal.timeout(15000),
  });

  const payload = await response.json().catch(() => ({}));

  if (!response.ok) {
    const message = payload.message || `NextRep returned HTTP ${response.status}.`;
    const error = new Error(message);
    error.details = payload.errors || payload;
    throw error;
  }

  return payload;
}

function validSubmission(args) {
  return args
    && typeof args.idempotency_key === "string"
    && args.idempotency_key.length >= 8
    && typeof args.title === "string"
    && args.title.length >= 5
    && /^\d{4}-\d{2}-\d{2}$/.test(args.date)
    && Array.isArray(args.entries)
    && args.entries.length > 0;
}

async function callTool(name, args, env) {
  if (name === "get_current_training_programme") {
    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/programme");
    return toolResult({ status: "ok", programmes: payload.data || [] });
  }

  if (name === "submit_workout_session") {
    if (!validSubmission(args)) {
      return toolResult({
        error: "invalid_arguments",
        message: "A valid idempotency key, title, date, and at least one entry are required.",
      }, true);
    }

    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/workouts", {
      method: "POST",
      body: JSON.stringify(args),
    });

    return toolResult({
      workout_id: payload.data.id,
      save_status: payload.save_status,
      idempotency_key: args.idempotency_key,
    });
  }

  return toolResult({ error: "unknown_tool", message: `Unknown tool: ${name}` }, true);
}

async function handleMcp(request, env) {
  const userId = request.headers.get("oai-authenticated-user-id");
  if (!userId) {
    return json({ error: "authentication_required" }, 401);
  }

  let message;
  try {
    message = await request.json();
  } catch {
    return rpcError(null, -32700, "Parse error");
  }

  const { id = null, method, params = {} } = message;

  if (method === "server/discover") {
    return rpcResult(id, {
      supportedVersions: ["2026-07-28"],
      capabilities: { tools: {} },
      serverInfo: { name: "NextRep Gym Ralph", version: "0.1.0" },
    });
  }

  if (method === "initialize") {
    return rpcResult(id, {
      protocolVersion: "2026-07-28",
      capabilities: { tools: {} },
      serverInfo: { name: "NextRep Gym Ralph", version: "0.1.0" },
    });
  }

  if (method === "tools/list") {
    return rpcResult(id, { tools });
  }

  if (method === "tools/call") {
    try {
      return rpcResult(id, await callTool(params.name, params.arguments || {}, env));
    } catch (error) {
      return rpcResult(id, toolResult({
        error: "nextrep_request_failed",
        message: error.message,
        details: error.details || null,
      }, true));
    }
  }

  return rpcError(id, -32601, "Method not found");
}

export default {
  async fetch(request, env, ctx) {
    void ctx;
    const url = new URL(request.url);

    if (url.pathname === "/mcp" && request.method === "POST") {
      return handleMcp(request, env);
    }

    if (url.pathname === "/health" && request.method === "GET") {
      return json({ status: "ok", nextrep_configured: configured(env) });
    }

    if (url.pathname === "/" && request.method === "GET") {
      return new Response(page, {
        headers: { "content-type": "text/html; charset=utf-8" },
      });
    }

    return new Response("Not found", { status: 404 });
  },
};
