/**
 * Device-principal routes used by the Windows agent (spec sections 10-12, endpoint inventory section 23).
 * They authenticate with a bound device credential instead of a portal session, can only touch the
 * bound employee's sessions, and never browse employee, task or payroll data.
 */
import type * as T from "@/lib/types";
import type { MockDb } from "../db";
import { fail, nowIso, uuid, validation, type MockReq } from "../helpers";
import { route } from "../routes";

const MIN = 60000;
const LEASE_MINUTES = 5;
const MAX_EVENTS_PER_BATCH = 500;
const MAX_INTERVAL_MS = 15 * MIN;
const SKEW_MS = 2 * MIN;
const EVENT_KINDS = ["APP_INTERVAL", "DOMAIN_INTERVAL", "IDLE_INTERVAL", "URL_UNAVAILABLE", "HEARTBEAT"] as const;

export interface AgentEvent {
  eventId: string;
  seq: number;
  kind: (typeof EVENT_KINDS)[number];
  start: string;
  durationMs: number;
  app?: string | null;
  domain?: string | null;
  policyVersion?: number;
}

export interface BatchResult {
  batchId: string;
  accepted: string[];
  duplicates: string[];
  rejected: { eventId: string; reason: string }[];
  nextExpectedSeq: number;
}

function hash(s: string): string {
  let h = 0x811c9dc5;
  for (let i = 0; i < s.length; i++) h = Math.imul(h ^ s.charCodeAt(i), 16777619) >>> 0;
  return h.toString(16);
}

function approvedMonitoringPolicy(db: MockDb) {
  return db.policies.filter((p) => p.type === "MONITORING" && p.status === "APPROVED").sort((a, b) => b.version - a.version)[0];
}

/** Resolve the calling device from its credential; revoked devices and inactive employees are denied. */
function authDevice(req: MockReq): T.Device {
  const cred = String(req.body?.deviceCredential ?? req.query.deviceCredential ?? "");
  const creds = req.db.deviceCredentials ?? {};
  const deviceId = Object.keys(creds).find((id) => creds[id] === hash(cred));
  const device = req.db.devices.find((d) => d.id === deviceId);
  if (!cred || !device) fail(401, "AUTH_REQUIRED", "Unknown device credential.");
  if (device!.status !== "ACTIVE") fail(401, "AUTH_REQUIRED", "This device has been revoked.");
  const emp = req.db.employees.find((e) => e.id === device!.employeeId);
  if (emp?.employmentStatus !== "ACTIVE") fail(401, "AUTH_REQUIRED", "The bound employee is not active.");
  device!.lastSeen = nowIso();
  return device!;
}

function ownSession(req: MockReq, device: T.Device): T.TrackingSession {
  const s = req.db.sessions.find((x) => x.id === req.params.id);
  if (!s || s.deviceId !== device.id) fail(404, "NOT_FOUND", "Session not found for this device.");
  return s!;
}

function isCheckedIn(db: MockDb, employeeId: string): boolean {
  const since = Date.now() - 20 * 3600000;
  const last = db.attendanceEvents
    .filter((e) => e.employeeId === employeeId && new Date(e.occurredAt).getTime() >= since)
    .sort((a, b) => a.occurredAt.localeCompare(b.occurredAt))
    .at(-1);
  return !!last && (last.kind === "CHECK_IN" || last.kind === "BREAK_END");
}

function hasAcknowledged(db: MockDb, employeeId: string, version?: number): boolean {
  const prof = db.privateProfiles.find((p) => p.employeeId === employeeId);
  return !!version && !!prof?.acknowledgements.some((a) => a.policyType === "MONITORING" && a.version === version);
}

/** Send domain only: strip scheme, path, query and fragment (section 11). */
export function domainOnly(value?: string | null): string | null {
  if (!value) return null;
  const v = value.trim().toLowerCase();
  try {
    return new URL(v.includes("://") ? v : `https://${v}`).hostname || null;
  } catch {
    return null;
  }
}

export const agentRoutes = [
  /** Exchange a single-use enrollment code for a device credential, after policy acknowledgement. */
  route("POST", "/agent/enroll", (req) => {
    const { db } = req;
    const code = String(req.body.code ?? "").trim().toUpperCase();
    const entry = db.enrollmentCodes.find((c) => c.code === code);
    if (!entry || entry.used) fail(401, "AUTH_REQUIRED", "This enrollment code is invalid or already used.");
    if (new Date(entry!.expiresAt).getTime() < Date.now()) fail(401, "AUTH_REQUIRED", "This enrollment code has expired. Request a new one in the portal.");
    if (!req.body.publicKey) validation({ publicKey: "The agent must send its generated public key." });
    const policy = approvedMonitoringPolicy(db);
    if (!policy || req.body.acknowledgedPolicyVersion !== policy.version)
      fail(422, "POLICY_BLOCKED", "The employee must confirm the current monitoring policy version before enrollment.");
    entry!.used = true;
    const device: T.Device = {
      id: `dev-${uuid()}`, employeeId: entry!.employeeId, hostname: String(req.body.hostname ?? "WINDOWS-PC").slice(0, 63),
      agentVersion: String(req.body.agentVersion ?? "1.0.3"), status: "ACTIVE", enrolledAt: nowIso(), lastSeen: nowIso(), policyVersion: policy!.version,
    };
    db.devices.push(device);
    const credential = `dvc_${uuid().replace(/-/g, "")}`;
    db.deviceCredentials = { ...(db.deviceCredentials ?? {}), [device.id]: hash(credential) };
    const prof = db.privateProfiles.find((p) => p.employeeId === entry!.employeeId);
    if (prof && !hasAcknowledged(db, entry!.employeeId, policy!.version))
      prof.acknowledgements.push({ policyType: "MONITORING", version: policy!.version, acknowledgedAt: nowIso() });
    return { deviceId: device.id, deviceCredential: credential, policyVersion: policy!.version };
  }, { public: true }),

  /** Signed/authenticated policy config; changing collection scope requires a new acknowledgement. */
  route("GET", "/agent/config", (req) => {
    const device = authDevice(req);
    const p = approvedMonitoringPolicy(req.db);
    return {
      deviceId: device.id,
      policyVersion: p?.version ?? 0,
      acknowledged: hasAcknowledged(req.db, device.employeeId, p?.version),
      killSwitch: !!req.db.sim.agentKillSwitch,
      leaseMinutes: LEASE_MINUTES,
      config: p?.config ?? {},
      exclusions: { apps: ["1Password.exe", "KeePass.exe", "Bitwarden.exe"], domains: ["accounts.google.com", "bank.example"] },
      limits: { maxEventsPerBatch: MAX_EVENTS_PER_BATCH, maxBatchBytes: 1024 * 1024, flushSeconds: 60, spoolBytes: 256 * 1024 * 1024 },
    };
  }, { public: true }),

  /** Start requires a valid device, acknowledged policy and an authorized attendance interval. */
  route("POST", "/agent/sessions", (req) => {
    const { db } = req;
    const device = authDevice(req);
    if (db.sim.agentKillSwitch) fail(422, "POLICY_BLOCKED", "Collection is disabled organization-wide.");
    const p = approvedMonitoringPolicy(db);
    if (!hasAcknowledged(db, device.employeeId, p?.version)) fail(422, "POLICY_BLOCKED", "Acknowledge the current monitoring policy first.");
    if (!isCheckedIn(db, device.employeeId)) fail(422, "POLICY_BLOCKED", "No authorized attendance interval. Check in first.");
    // One accepted session per employee: a takeover explicitly closes the prior one.
    for (const s of db.sessions.filter((x) => x.employeeId === device.employeeId && x.state !== "STOPPED")) {
      s.state = "STOPPED";
      s.endedAt = nowIso();
    }
    const s: T.TrackingSession = {
      id: `ses-${uuid()}`, employeeId: device.employeeId, deviceId: device.id, taskId: req.body.taskId || undefined, state: "ACTIVE", offline: false,
      startedAt: nowIso(), authorizationExpiresAt: new Date(Date.now() + LEASE_MINUTES * MIN).toISOString(), policyVersion: p!.version,
      activeMinutes: 0, idleMinutes: 0, pausedMinutes: 0, unknownMinutes: 0, screenshotCount: 0, pendingUploads: 0,
    };
    db.sessions.push(s);
    db.activity[s.id] = [];
    return { session: s, leaseExpiresAt: s.authorizationExpiresAt };
  }, { public: true }),

  /** Lease refresh (proposed every minute, 5-minute lease). The kill switch stops collection here. */
  route("POST", "/agent/sessions/:id/lease", (req) => {
    const device = authDevice(req);
    const s = ownSession(req, device);
    if (s.state === "STOPPED") fail(409, "INVALID_TRANSITION", "Session is stopped. Stop collecting.");
    if (req.db.sim.agentKillSwitch) {
      s.state = "STOPPED";
      s.endedAt = nowIso();
      return { collect: false, reason: "KILL_SWITCH", leaseExpiresAt: nowIso() };
    }
    s.authorizationExpiresAt = new Date(Date.now() + LEASE_MINUTES * MIN).toISOString();
    s.offline = false;
    return { collect: s.state === "ACTIVE" || s.state === "IDLE", state: s.state, leaseExpiresAt: s.authorizationExpiresAt };
  }, { public: true }),

  /**
   * Telemetry batch. Acknowledged only after durable commit; duplicates by (device, eventId) are
   * reported, sequence gaps create unknown-coverage gaps (never fabricated events), and events outside
   * session authority are rejected.
   */
  route("POST", "/agent/batches", (req) => {
    const { db } = req;
    const device = authDevice(req);
    const events = (req.body.events ?? []) as AgentEvent[];
    if (!Array.isArray(events)) validation({ events: "events must be an array." });
    if (events.length > MAX_EVENTS_PER_BATCH) fail(413, "FILE_TOO_LARGE", `A batch may contain at most ${MAX_EVENTS_PER_BATCH} events.`);
    if (req.body.schemaVersion !== 1) validation({ schemaVersion: "Unsupported schema version." });
    const s = db.sessions.find((x) => x.id === req.body.sessionId);
    if (!s || s.deviceId !== device.id) fail(404, "NOT_FOUND", "Session not found for this device.");

    const ingest = (db.agentIngest ??= {});
    const state = (ingest[device.id] ??= { eventIds: [], nextSeq: 1 });
    const seen = new Set(state.eventIds);
    const result: BatchResult = { batchId: String(req.body.batchId ?? uuid()), accepted: [], duplicates: [], rejected: [], nextExpectedSeq: state.nextSeq };
    const sessionStart = new Date(s!.startedAt).getTime();
    const sessionEnd = s!.endedAt ? new Date(s!.endedAt).getTime() : Date.now() + SKEW_MS;
    const rows = (db.activity[s!.id] ??= []);

    for (const ev of [...events].sort((a, b) => a.seq - b.seq)) {
      if (!ev?.eventId) {
        result.rejected.push({ eventId: String(ev?.eventId ?? ""), reason: "MISSING_EVENT_ID" });
        continue;
      }
      if (seen.has(ev.eventId)) {
        result.duplicates.push(ev.eventId);
        continue;
      }
      if (!EVENT_KINDS.includes(ev.kind)) {
        result.rejected.push({ eventId: ev.eventId, reason: "UNKNOWN_KIND" });
        continue;
      }
      const start = new Date(ev.start).getTime();
      if (!Number.isFinite(start) || !Number.isInteger(ev.durationMs) || ev.durationMs < 0 || ev.durationMs > MAX_INTERVAL_MS) {
        result.rejected.push({ eventId: ev.eventId, reason: "INVALID_INTERVAL" });
        continue;
      }
      if (start < sessionStart - SKEW_MS || start + ev.durationMs > sessionEnd) {
        result.rejected.push({ eventId: ev.eventId, reason: "OUTSIDE_SESSION_AUTHORITY" });
        continue;
      }
      if (ev.policyVersion !== undefined && ev.policyVersion !== s!.policyVersion) {
        result.rejected.push({ eventId: ev.eventId, reason: "POLICY_VERSION_MISMATCH" });
        continue;
      }
      // Sequence gap: record unknown coverage instead of inventing events.
      if (ev.seq > state.nextSeq) {
        db.gaps.push({ id: `gap-${uuid()}`, sessionId: s!.id, start: new Date(start).toISOString(), end: new Date(start).toISOString(), reason: "SEQUENCE_GAP" });
      }
      state.nextSeq = Math.max(state.nextSeq, ev.seq + 1);
      seen.add(ev.eventId);
      state.eventIds.push(ev.eventId);
      result.accepted.push(ev.eventId);

      const minutes = Math.round(ev.durationMs / MIN);
      if (ev.kind === "APP_INTERVAL" && ev.app) {
        const row = rows.find((r) => r.kind === "APP" && r.label === ev.app);
        if (row) row.minutes += minutes;
        else rows.push({ label: ev.app, kind: "APP", minutes });
      } else if (ev.kind === "DOMAIN_INTERVAL") {
        const domain = domainOnly(ev.domain);
        if (domain) {
          const row = rows.find((r) => r.kind === "DOMAIN" && r.label === domain);
          if (row) row.minutes += minutes;
          else rows.push({ label: domain, kind: "DOMAIN", minutes });
        }
      } else if (ev.kind === "IDLE_INTERVAL") {
        s!.idleMinutes += minutes;
      }
    }
    result.nextExpectedSeq = state.nextSeq;
    return result;
  }, { public: true }),

  /** Stop: no new collection; pending authorized data may still upload afterwards. */
  route("POST", "/agent/sessions/:id/stop", (req) => {
    const device = authDevice(req);
    const s = ownSession(req, device);
    if (s.state !== "STOPPED") {
      s.state = "STOPPED";
      s.endedAt = nowIso();
    }
    return { session: s };
  }, { public: true }),
];
