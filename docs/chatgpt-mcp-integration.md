# NextRep ChatGPT MCP integration

Status: minimal proof of concept implemented on 30 November 2026, including a private ChatGPT Sites plugin for Pro/mobile use.

## Compatibility findings

- Full custom MCP support, including write tools, is currently available in ChatGPT Business and Enterprise/Edu on the web. Business admins/owners can create and publish the connection; Enterprise/Edu can additionally delegate creation and access through RBAC.
- ChatGPT Pro can connect custom MCP servers with read/fetch permissions, but cannot currently use the write tool. The current OpenAI guidance does not offer full custom MCP access to Plus.
- Connected apps can be used inside ChatGPT Projects. A normal existing Gym Ralph chat can be moved into a Project when the **Move to project** action is available. A chat created with a custom GPT cannot be moved; create a new Project chat instead.
- Direct custom MCP connections cannot currently be invoked from the iOS app. The implemented workaround is a private Site-hosted plugin: plugins work in ordinary ChatGPT chats on mobile, while the Site calls the scoped NextRep API.
- ChatGPT requires a remote public HTTPS MCP URL, or a Secure MCP Tunnel for a private/local deployment. The Laravel MCP endpoint uses Streamable HTTP.

OpenAI sources:

- <https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt>
- <https://help.openai.com/en/articles/10169521-projects-in-chatgpt>
- <https://developers.openai.com/api/docs/guides/custom-mcp-server>

## Proof of concept

### Pro and mobile route

The private Site lives at:

```text
https://nextrep-gym-ralph.daveoliveruk.chatgpt.site
```

Its source is in `sites/nextrep-chatgpt`. The Site exposes its tools from its own `/mcp` endpoint and forwards them to dedicated NextRep routes, including:

```text
GET  /api/integrations/chatgpt/programme   mcp:read
POST /api/integrations/chatgpt/workouts    mcp:write
GET  /api/integrations/chatgpt/field-notes mcp:read
POST /api/integrations/chatgpt/field-notes mcp:write
```

This is the primary route for the Pro account because a direct custom MCP connection cannot perform writes on Pro. The Site and its generated plugin remain private to the owner.

After deploying the Laravel changes, create a 90-day integration token on the production host:

```bash
php artisan nextrep:issue-chatgpt-token your-nextrep-email@example.com
```

Set the resulting value as the secret `NEXTREP_API_TOKEN` in the Site's environment settings. `NEXTREP_API_BASE_URL` is already configured as `https://nextrep-api.dolved.com`. Never put the token in source control or ordinary chat text.

The field-notes write is additionally synchronised to the fixed
`davidoliver1984/nextrep-unified` repository path
`docs/GYM_RALPH_V2_FIELD_NOTES.md`. Configure the production API with the
server-side `GITHUB_FIELD_NOTES_TOKEN`; callers cannot choose a repository,
branch, or path. Notes are stored in NextRep before synchronisation, keyed by
user and idempotency key, and GitHub SHA conflicts are retried without
overwriting concurrent journal edits.

Install the generated plugin from **Plugins → Personal → Created by you → NextRep Gym Ralph**, then select it in the existing Gym Ralph conversation on iOS. A new chat may be required immediately after installation for the tools to appear; the existing Gym Ralph chat can use it once the plugin is available to the composer.

### Direct Laravel MCP route

Endpoint:

```text
POST /mcp/nextrep
```

The endpoint is protected by Laravel Sanctum. Its tools also enforce token abilities independently:

| Tool | Ability | Purpose |
| --- | --- | --- |
| `get_current_training_programme` | `mcp:read` | Returns the authenticated user's workout templates and canonical NextRep exercise IDs. |
| `submit_workout_session` | `mcp:write` | Creates one completed workout and returns its workout ID and save status. |
| `get_field_notes` | `mcp:read` | Returns the authenticated user's structured product observations and sync status. |
| `append_field_note` | `mcp:write` | Stores an idempotent observation and appends it to the designated journal. |

For a local POC token, issue a short-lived Sanctum token for the intended user with `mcp:read`, `mcp:write`, or both. Do not reuse the normal web-app login token: those tokens now carry only the `api` ability.

Example tool result from a first submission:

```json
{
  "workout_id": 42,
  "save_status": "created",
  "idempotency_key": "gym-ralph-2026-11-30-strength-a"
}
```

Repeating the same call with the same authenticated user and idempotency key returns the original workout ID with `save_status: "already_saved"`. A unique database constraint prevents duplicate workouts per user.

The write tool deliberately reuses `StoreWorkoutRequest` validation and the existing `CreateWorkout` action. The read tool reuses `ListWorkoutTemplatesForUser`. In this POC, the existing integer `exercises.id` is the canonical identifier and is returned by the programme tool for later submissions.

## ChatGPT test setup

1. Deploy the Laravel API behind HTTPS, or expose it through a Secure MCP Tunnel.
2. Create a dedicated, expiring credential for one NextRep user with the minimum required ability.
3. In ChatGPT on the web, open Plugins, add a custom MCP server, and enter the full `/mcp/nextrep` URL.
4. Configure authentication and inspect the two discovered tools before enabling them.
5. In the Gym Ralph Project, explicitly select or `@` mention NextRep for the first tests.
6. Submit a disposable workout twice with the same idempotency key and verify that both responses contain the same workout ID.

The Sanctum bearer-token setup is suitable for this private, single-user POC. A multi-user or publicly distributed NextRep plugin should use OAuth 2.1 discovery and short-lived user grants (Laravel Passport is the Laravel MCP package's supported OAuth path), rather than a shared Site secret.

## Full integration roadmap

1. **Workout data model**
   - Add immutable public exercise identifiers if database IDs must ever be portable across environments.
   - Model performed sets individually so mixed loads/reps, duration work, assisted/bodyweight movements, and partial completion are representable.
   - Add workout-level session notes and a revision/version column.

2. **Authentication and audit**
   - Add OAuth 2.1 authorization-code flow with PKCE, refresh tokens, protected-resource metadata, and narrowly defined read/write scopes.
   - Record tool name, user, credential/client, idempotency key, workout ID, timestamp, and outcome without logging sensitive bearer tokens.

3. **Remaining tools**
   - `get_exercise_history`: scoped history for canonical exercise IDs.
   - `get_personal_bests`: PBs with metric and provenance.
   - `amend_workout_session`: validated update with optimistic concurrency and a structured change result.
   - `get_weekly_training_summary`: deterministic server-side totals and PBs for a requested ISO week; ChatGPT supplies the coaching narrative.

4. **Reliability and rollout**
   - Add concurrent idempotency tests, OAuth integration tests, rate limits, request-size limits, production observability, and retention rules.
   - Keep tool inputs backward compatible. ChatGPT freezes approved tool definitions until an admin refreshes and republishes the connection.
   - Pilot read-only first, then enable the write tool for one user, and only then add amendments.

NextRep remains authoritative: all facts and aggregates come from the API; Project memory and chat text are context, not the system of record.
