import assert from "node:assert/strict";
import test from "node:test";
import worker from "../worker/index.js";

const identityHeaders = {
  "content-type": "application/json",
  "oai-authenticated-user-id": "site-user-1",
};

function mcpRequest(body) {
  return new Request("https://nextrep-gym-ralph.example/mcp", {
    method: "POST",
    headers: identityHeaders,
    body: JSON.stringify(body),
  });
}

test("lists the read and write tools", async () => {
  const response = await worker.fetch(mcpRequest({
    jsonrpc: "2.0",
    id: 1,
    method: "tools/list",
  }), {}, {});
  const payload = await response.json();

  assert.deepEqual(
    payload.result.tools.map((tool) => tool.name),
    [
      "get_current_training_programme",
      "resolve_exercises",
      "register_exercise_alias",
      "get_workout_history",
      "get_workout",
      "get_exercise_history",
      "submit_workout_session",
      "update_workout_session",
      "record_body_measurement",
      "get_body_measurement_history",
      "record_daily_activity",
      "get_daily_activity",
    ],
  );
  const submit = payload.result.tools.find((tool) => tool.name === "submit_workout_session");
  const update = payload.result.tools.find((tool) => tool.name === "update_workout_session");
  assert.deepEqual(submit.annotations, {
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
  });
  assert.equal(submit.inputSchema.properties.confirmed.const, true);
  assert.ok(submit.inputSchema.required.includes("confirmed"));
  assert.equal(update.annotations.destructiveHint, true);
  assert.ok(update.inputSchema.required.includes("confirmed"));
});

test("rejects MCP calls without a Sites identity", async () => {
  const response = await worker.fetch(new Request("https://example.com/mcp", {
    method: "POST",
    headers: { "content-type": "application/json" },
    body: JSON.stringify({ jsonrpc: "2.0", id: 1, method: "tools/list" }),
  }), {}, {});

  assert.equal(response.status, 401);
});

test("returns a structured idempotent save result", async (context) => {
  const originalFetch = globalThis.fetch;
  context.after(() => {
    globalThis.fetch = originalFetch;
  });

  globalThis.fetch = async (url, options) => {
    assert.equal(url, "https://nextrep.example/api/integrations/chatgpt/workouts/v2");
    assert.equal(options.headers.authorization, "Bearer secret-token");

    return Response.json({
      workout_id: 42,
      save_status: "created",
    }, { status: 201 });
  };

  const response = await worker.fetch(mcpRequest({
    jsonrpc: "2.0",
    id: 2,
    method: "tools/call",
    params: {
      name: "submit_workout_session",
      arguments: {
        confirmed: true,
        idempotency_key: "gym-ralph-2026-11-30",
        title: "Strength session",
        date: "2026-11-30",
        entries: [{ exercise_id: 1, sets: [{ weight: 100, repetitions: 5 }] }],
      },
    },
  }), {
    NEXTREP_API_BASE_URL: "https://nextrep.example/",
    NEXTREP_API_TOKEN: "secret-token",
  }, {});
  const payload = await response.json();

  assert.deepEqual(payload.result.structuredContent, {
    workout_id: 42,
    save_status: "created",
    idempotency_key: "gym-ralph-2026-11-30",
  });
});

test("rejects unconfirmed workout writes before calling NextRep", async (context) => {
  const originalFetch = globalThis.fetch;
  context.after(() => { globalThis.fetch = originalFetch; });
  globalThis.fetch = async () => {
    assert.fail("Unconfirmed writes must not reach NextRep");
  };

  for (const [name, arguments_] of [
    ["submit_workout_session", {
      idempotency_key: "unconfirmed-session",
      title: "Unconfirmed session",
      date: "2026-11-30",
      entries: [{ exercise_id: 1, sets: [{ weight: 100, repetitions: 5 }] }],
    }],
    ["update_workout_session", { workout_id: 680, notes: "Unconfirmed change" }],
  ]) {
    const response = await worker.fetch(mcpRequest({
      jsonrpc: "2.0",
      id: 20,
      method: "tools/call",
      params: { name, arguments: arguments_ },
    }), {
      NEXTREP_API_BASE_URL: "https://nextrep.example/",
      NEXTREP_API_TOKEN: "secret-token",
    }, {});
    const payload = await response.json();
    assert.equal(payload.result.isError, true);
  }
});

test("proxies filtered workout history", async (context) => {
  const originalFetch = globalThis.fetch;
  context.after(() => { globalThis.fetch = originalFetch; });
  globalThis.fetch = async (url) => {
    assert.equal(url, "https://nextrep.example/api/integrations/chatgpt/workouts?from=2026-11-24&to=2026-11-30&limit=10");
    return Response.json({ data: [{ workout_id: 41 }], count: 1 });
  };

  const response = await worker.fetch(mcpRequest({
    jsonrpc: "2.0",
    id: 3,
    method: "tools/call",
    params: {
      name: "get_workout_history",
      arguments: { from: "2026-11-24", to: "2026-11-30", limit: 10 },
    },
  }), {
    NEXTREP_API_BASE_URL: "https://nextrep.example/",
    NEXTREP_API_TOKEN: "secret-token",
  }, {});
  const payload = await response.json();

  assert.equal(payload.result.structuredContent.count, 1);
  assert.equal(payload.result.structuredContent.workouts[0].workout_id, 41);
});
