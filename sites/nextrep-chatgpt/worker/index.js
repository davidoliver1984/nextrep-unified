const setSchema = {
  type: "object",
  properties: {
    set_id: { type: "integer", minimum: 1 },
    set_number: { type: "integer", minimum: 1 },
    weight: { type: ["number", "null"], minimum: 0 },
    weight_unit: { type: "string", enum: ["kg", "lb", "bodyweight"] },
    weight_convention: { type: ["string", "null"], enum: ["per_hand", "total_load", "machine_setting", "added_bodyweight", "assistance", null] },
    repetitions: { type: ["integer", "null"], minimum: 0 },
    duration_seconds: { type: ["integer", "null"], minimum: 1 },
    distance: { type: ["number", "null"], minimum: 0 },
    distance_unit: { type: ["string", "null"], enum: ["m", "km", "mi", null] },
    side: { type: ["string", "null"], enum: ["left", "right", "bilateral", null] },
    set_type: { type: "string", enum: ["warm_up", "working", "top_set", "back_off", "drop_set"] },
    rpe: { type: ["number", "null"], minimum: 0, maximum: 10 },
    rir: { type: ["number", "null"], minimum: 0, maximum: 10 },
    rest_seconds: { type: ["integer", "null"], minimum: 0 },
    tempo: { type: ["string", "null"] },
    failed_repetitions: { type: "integer", minimum: 0 },
    partial_repetitions: { type: "integer", minimum: 0 },
    termination_reason: { type: ["string", "null"] },
    range_of_motion_notes: { type: ["string", "null"] },
    notes: { type: ["string", "null"] },
  },
  additionalProperties: false,
};

const entrySchema = {
  type: "object",
  properties: {
    entry_id: { type: "integer", minimum: 1 },
    exercise_id: { type: "integer", minimum: 1, description: "Canonical NextRep exercise ID." },
    position: { type: "integer", minimum: 1 },
    notes: { type: ["string", "null"] },
    sets: { type: "array", minItems: 1, items: setSchema },
  },
  required: ["exercise_id", "sets"],
  additionalProperties: false,
};

const workoutProperties = {
  confirmed: {
    type: "boolean",
    const: true,
    description: "Must be true only after the athlete explicitly confirms this exact workout write.",
  },
  idempotency_key: { type: "string", minLength: 8, maxLength: 100 },
  title: { type: "string", minLength: 3, maxLength: 255 },
  date: { type: "string", format: "date" },
  started_at: { type: ["string", "null"], description: "Local time as HH:MM." },
  finished_at: { type: ["string", "null"], description: "Local time as HH:MM." },
  duration_seconds: { type: ["integer", "null"], minimum: 0 },
  timezone: { type: ["string", "null"] },
  training_phase: { type: ["string", "null"] },
  workout_template_id: { type: ["integer", "null"], minimum: 1 },
  status: { type: "string", enum: ["planned", "in_progress", "completed", "void"] },
  notes: { type: ["string", "null"] },
  recovery_observations: { type: ["string", "null"] },
  energy_level: { type: ["integer", "null"], minimum: 1, maximum: 10 },
  difficulty: { type: ["integer", "null"], minimum: 1, maximum: 10 },
  source: { type: "string" },
  entries: { type: "array", minItems: 1, items: entrySchema },
};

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
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "resolve_exercises",
    description: "Resolve one or more conversational exercise names to existing canonical NextRep exercises. If several match, return candidates rather than guessing.",
    inputSchema: {
      type: "object",
      properties: {
        names: { type: "array", minItems: 1, maxItems: 50, items: { type: "string" } },
        exercise_ids: { type: "array", minItems: 1, maxItems: 50, items: { type: "integer", minimum: 1 } },
        limit: { type: "integer", minimum: 1, maximum: 10 },
      },
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "register_exercise_alias",
    description: "Register or update an athlete-specific exercise alias only after the athlete explicitly confirms the canonical exercise mapping.",
    inputSchema: {
      type: "object",
      properties: {
        alias: { type: "string", minLength: 2, maxLength: 100 },
        exercise_id: { type: "integer", minimum: 1 },
        confirmed: { type: "boolean", const: true },
        notes: { type: ["string", "null"], maxLength: 2000 },
      },
      required: ["alias", "exercise_id", "confirmed"],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "get_workout_history",
    description: "Retrieve completed NextRep workouts with exact exercise and set data, optionally filtered by date range, exercise, programme, or training phase.",
    inputSchema: {
      type: "object",
      properties: {
        date: { type: "string", format: "date" },
        from: { type: "string", format: "date" },
        to: { type: "string", format: "date" },
        exercise_id: { type: "integer", minimum: 1 },
        programme_id: { type: "integer", minimum: 1 },
        training_phase: { type: "string" },
        limit: { type: "integer", minimum: 1, maximum: 100 },
      },
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "get_workout",
    description: "Retrieve one NextRep workout by its stable workout ID, including notes and stable entry/set IDs.",
    inputSchema: {
      type: "object",
      properties: { workout_id: { type: "integer", minimum: 1 } },
      required: ["workout_id"],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "get_exercise_history",
    description: "Return recent underlying performances and working weights for a canonical exercise.",
    inputSchema: {
      type: "object",
      properties: {
        exercise_id: { type: "integer", minimum: 1 },
        from: { type: "string", format: "date" },
        to: { type: "string", format: "date" },
        limit: { type: "integer", minimum: 1, maximum: 100 },
      },
      required: ["exercise_id"],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "submit_workout_session",
    description:
      "Save one completed workout in NextRep only after the athlete explicitly confirms the exact write. Reuse the same idempotency key when retrying the same session.",
    inputSchema: {
      type: "object",
      properties: workoutProperties,
      required: ["confirmed", "idempotency_key", "title", "date", "entries"],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "update_workout_session",
    description: "Amend an existing workout only after the athlete explicitly confirms the exact changes. Uses stable workout, entry, and set IDs and can add, correct, or remove sets without creating a second session.",
    inputSchema: {
      type: "object",
      properties: {
        workout_id: { type: "integer", minimum: 1 },
        ...workoutProperties,
        replace_entries: { type: "boolean" },
        delete_entry_ids: { type: "array", items: { type: "integer", minimum: 1 } },
        delete_set_ids: { type: "array", items: { type: "integer", minimum: 1 } },
      },
      required: ["workout_id", "confirmed"],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "record_body_measurement",
    description: "Idempotently record a bodyweight or waist measurement in NextRep.",
    inputSchema: {
      type: "object",
      properties: {
        idempotency_key: { type: "string", minLength: 8, maxLength: 100 },
        measured_at: { type: "string", format: "date-time" },
        type: { type: "string", enum: ["bodyweight", "waist"] },
        value: { type: "number", minimum: 0 },
        unit: { type: "string", enum: ["kg", "lb", "stone", "cm", "in"] },
        source: { type: "string" },
        conditions: { type: ["string", "null"] },
        notes: { type: ["string", "null"] },
      },
      required: ["idempotency_key", "measured_at", "type", "value", "unit"],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "get_body_measurement_history",
    description: "Retrieve stored bodyweight, waist, and imported body-composition measurements with optional type and date filters.",
    inputSchema: {
      type: "object",
      properties: {
        type: { type: "string" },
        from: { type: "string", format: "date" },
        to: { type: "string", format: "date" },
        limit: { type: "integer", minimum: 1, maximum: 365 },
      },
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "record_daily_activity",
    description: "Create or update daily steps and related activity values for a date and source.",
    inputSchema: {
      type: "object",
      properties: {
        date: { type: "string", format: "date" },
        steps: { type: ["integer", "null"], minimum: 0 },
        step_goal: { type: ["integer", "null"], minimum: 0 },
        distance: { type: ["number", "null"], minimum: 0 },
        distance_unit: { type: ["string", "null"], enum: ["m", "km", "mi", null] },
        active_minutes: { type: ["integer", "null"], minimum: 0 },
        walking_duration_seconds: { type: ["integer", "null"], minimum: 0 },
        estimated_calories: { type: ["number", "null"], minimum: 0 },
        source: { type: "string" },
        notes: { type: ["string", "null"] },
      },
      required: ["date"],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "get_daily_activity",
    description: "Retrieve stored daily steps and activity history with optional date and source filters.",
    inputSchema: {
      type: "object",
      properties: {
        from: { type: "string", format: "date" },
        to: { type: "string", format: "date" },
        source: { type: "string" },
        limit: { type: "integer", minimum: 1, maximum: 365 },
      },
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "get_field_notes",
    description: "Retrieve structured Gym Ralph product observations and their canonical journal synchronisation status.",
    inputSchema: {
      type: "object",
      properties: {
        date: { type: "string", format: "date" },
        from: { type: "string", format: "date" },
        to: { type: "string", format: "date" },
        category: { type: "string", maxLength: 100 },
        status: { type: "string", enum: ["open", "accepted", "implemented", "rejected"] },
        limit: { type: "integer", minimum: 1, maximum: 100 },
      },
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  },
  {
    name: "append_field_note",
    description: "Idempotently append a dated product observation to the single designated Gym Ralph V2 field-notes journal. This tool cannot select another repository or path.",
    inputSchema: {
      type: "object",
      properties: {
        date: { type: "string", format: "date" },
        title: { type: "string", minLength: 3, maxLength: 255 },
        category: { type: "string", minLength: 2, maxLength: 100 },
        observed_behaviour: { type: "string", maxLength: 20000 },
        expected_behaviour: { type: "string", maxLength: 20000 },
        impact: { type: "string", maxLength: 20000 },
        evidence_and_record_ids: { type: "string", maxLength: 20000 },
        proposed_v2_improvement: { type: "string", maxLength: 20000 },
        acceptance_criteria: { type: "string", maxLength: 20000 },
        status: { type: "string", enum: ["open", "accepted", "implemented", "rejected"] },
        idempotency_key: { type: "string", minLength: 8, maxLength: 100 },
      },
      required: [
        "date", "title", "category", "observed_behaviour", "expected_behaviour", "impact",
        "evidence_and_record_ids", "proposed_v2_improvement", "acceptance_criteria", "status", "idempotency_key",
      ],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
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
        <div class="tool"><code>resolve_exercises · get_workout_history · get_workout · get_exercise_history</code><span class="badge">Read</span></div>
        <div class="tool"><code>register_exercise_alias</code><span class="badge">Write</span></div>
        <div class="tool"><code>submit_workout_session · update_workout_session</code><span class="badge">Write</span></div>
        <div class="tool"><code>get_body_measurement_history · get_daily_activity</code><span class="badge">Read</span></div>
        <div class="tool"><code>record_body_measurement · record_daily_activity</code><span class="badge">Write</span></div>
        <div class="tool"><code>get_field_notes</code><span class="badge">Read</span></div>
        <div class="tool"><code>append_field_note</code><span class="badge">Write</span></div>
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
    && args.confirmed === true
    && typeof args.idempotency_key === "string"
    && args.idempotency_key.length >= 8
    && typeof args.title === "string"
    && args.title.length >= 5
    && /^\d{4}-\d{2}-\d{2}$/.test(args.date)
    && Array.isArray(args.entries)
    && args.entries.length > 0;
}

function queryString(args, allowed) {
  const params = new URLSearchParams();
  for (const key of allowed) {
    if (args[key] !== undefined && args[key] !== null && args[key] !== "") {
      params.set(key, String(args[key]));
    }
  }
  const encoded = params.toString();
  return encoded ? `?${encoded}` : "";
}

async function callTool(name, args, env) {
  if (name === "get_current_training_programme") {
    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/programme");
    return toolResult({ status: "ok", programmes: payload.data || [] });
  }

  if (name === "resolve_exercises") {
    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/exercises/resolve", {
      method: "POST",
      body: JSON.stringify(args),
    });
    return toolResult({ resolutions: payload.data || [] });
  }

  if (name === "register_exercise_alias") {
    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/exercise-aliases", {
      method: "PUT",
      body: JSON.stringify(args),
    });
    return toolResult(payload);
  }

  if (name === "get_workout_history") {
    const query = queryString(args, ["date", "from", "to", "exercise_id", "programme_id", "training_phase", "limit"]);
    const payload = await nextRepRequest(env, `/api/integrations/chatgpt/workouts${query}`);
    return toolResult({ workouts: payload.data || [], count: payload.count || 0 });
  }

  if (name === "get_workout") {
    const payload = await nextRepRequest(env, `/api/integrations/chatgpt/workouts/${args.workout_id}`);
    return toolResult(payload.data);
  }

  if (name === "get_exercise_history") {
    const query = queryString(args, ["from", "to", "limit"]);
    const payload = await nextRepRequest(env, `/api/integrations/chatgpt/exercises/${args.exercise_id}/history${query}`);
    return toolResult(payload);
  }

  if (name === "submit_workout_session") {
    if (!validSubmission(args)) {
      return toolResult({
        error: "invalid_arguments",
        message: "Explicit athlete confirmation plus a valid idempotency key, title, date, and at least one entry are required.",
      }, true);
    }

    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/workouts/v2", {
      method: "POST",
      body: JSON.stringify(args),
    });

    return toolResult({
      workout_id: payload.workout_id,
      save_status: payload.save_status,
      idempotency_key: args.idempotency_key,
    });
  }

  if (name === "update_workout_session") {
    if (args.confirmed !== true) {
      return toolResult({
        error: "confirmation_required",
        message: "The athlete must explicitly confirm the exact workout amendment before it can be saved.",
      }, true);
    }
    const { workout_id: workoutId, ...body } = args;
    const payload = await nextRepRequest(env, `/api/integrations/chatgpt/workouts/${workoutId}`, {
      method: "PATCH",
      body: JSON.stringify(body),
    });
    return toolResult(payload);
  }

  if (name === "record_body_measurement") {
    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/measurements", {
      method: "POST",
      body: JSON.stringify(args),
    });
    return toolResult(payload);
  }

  if (name === "get_body_measurement_history") {
    const query = queryString(args, ["type", "from", "to", "limit"]);
    const payload = await nextRepRequest(env, `/api/integrations/chatgpt/measurements${query}`);
    return toolResult({ measurements: payload.data || [], count: payload.count || 0 });
  }

  if (name === "record_daily_activity") {
    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/daily-activity", {
      method: "PUT",
      body: JSON.stringify(args),
    });
    return toolResult(payload);
  }

  if (name === "get_daily_activity") {
    const query = queryString(args, ["from", "to", "source", "limit"]);
    const payload = await nextRepRequest(env, `/api/integrations/chatgpt/daily-activity${query}`);
    return toolResult({ activities: payload.data || [], count: payload.count || 0 });
  }

  if (name === "get_field_notes") {
    const query = queryString(args, ["date", "from", "to", "category", "status", "limit"]);
    const payload = await nextRepRequest(env, `/api/integrations/chatgpt/field-notes${query}`);
    return toolResult({
      notes: payload.data || [],
      count: payload.count || 0,
      journal: payload.journal,
      canonical_journal: payload.canonical_journal,
    });
  }

  if (name === "append_field_note") {
    const payload = await nextRepRequest(env, "/api/integrations/chatgpt/field-notes", {
      method: "POST",
      body: JSON.stringify(args),
    });
    return toolResult({
      note_id: payload.note_id,
      save_status: payload.save_status,
      sync_status: payload.sync_status,
      github_commit_sha: payload.github_commit_sha,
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
