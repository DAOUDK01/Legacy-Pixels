import { beforeEach, describe, expect, it } from "vitest";
import { getDb, resetDb } from "../db";
import { mockRequest } from "../router";
import { ApiError } from "@/lib/api/transport";
import { domainOnly, type BatchResult } from "./agent";

const post = <T,>(path: string, body: unknown) => mockRequest<T>("POST", path, { body });

async function enrollAli() {
  const db = getDb();
  db.sim.latencyMs = 0;
  db.enrollmentCodes.push({ code: "TEST-CODE", employeeId: "emp-ali", expiresAt: new Date(Date.now() + 600000).toISOString(), used: false });
  // Authorized attendance interval for "now"
  db.attendanceEvents.push({ id: "ae-test", employeeId: "emp-ali", kind: "CHECK_IN", occurredAt: new Date().toISOString(), receivedAt: new Date().toISOString(), source: "WEB", flags: [] });
  return post<{ deviceCredential: string; deviceId: string }>("/agent/enroll", { code: "TEST-CODE", publicKey: "pk", acknowledgedPolicyVersion: 3, hostname: "TEST-PC" });
}

const ev = (seq: number, extra: Record<string, unknown> = {}) => ({
  eventId: `e-${seq}`, seq, kind: "APP_INTERVAL", start: new Date(Date.now() - 1000).toISOString(), durationMs: 60000, app: "design.exe", ...extra,
});

async function expectError(p: Promise<unknown>, code: string) {
  try {
    await p;
    throw new Error("expected failure");
  } catch (e) {
    expect(e).toBeInstanceOf(ApiError);
    expect((e as ApiError).code).toBe(code);
  }
}

describe("agent ingestion (sections 10-12, AC05/AC06)", () => {
  beforeEach(() => resetDb());

  it("enrollment codes are single use", async () => {
    await enrollAli();
    await expectError(post("/agent/enroll", { code: "TEST-CODE", publicKey: "pk", acknowledgedPolicyVersion: 3 }), "AUTH_REQUIRED");
  });

  it("replaying a batch twice creates no duplicates", async () => {
    const { deviceCredential } = await enrollAli();
    const { session } = await post<{ session: { id: string } }>("/agent/sessions", { deviceCredential });
    const batch = { deviceCredential, sessionId: session.id, schemaVersion: 1, batchId: "b1", events: [ev(1), ev(2)] };
    const first = await post<BatchResult>("/agent/batches", batch);
    const second = await post<BatchResult>("/agent/batches", batch);
    expect(first.accepted).toEqual(["e-1", "e-2"]);
    expect(second.accepted).toEqual([]);
    expect(second.duplicates).toEqual(["e-1", "e-2"]);
    expect(getDb().activity[session.id].find((r) => r.label === "design.exe")?.minutes).toBe(2);
  });

  it("sequence gaps create unknown coverage instead of invented events", async () => {
    const { deviceCredential } = await enrollAli();
    const { session } = await post<{ session: { id: string } }>("/agent/sessions", { deviceCredential });
    const r = await post<BatchResult>("/agent/batches", { deviceCredential, sessionId: session.id, schemaVersion: 1, events: [ev(1), ev(5)] });
    expect(r.nextExpectedSeq).toBe(6);
    expect(getDb().gaps.some((g) => g.sessionId === session.id && g.reason === "SEQUENCE_GAP")).toBe(true);
  });

  it("rejects events outside session authority and strips URLs to domains", async () => {
    const { deviceCredential } = await enrollAli();
    const { session } = await post<{ session: { id: string } }>("/agent/sessions", { deviceCredential });
    const old = ev(1, { start: new Date(Date.now() - 3600000).toISOString() });
    const url = ev(2, { kind: "DOMAIN_INTERVAL", app: null, domain: "https://figma.com/file/secret?x=1#y" });
    const r = await post<BatchResult>("/agent/batches", { deviceCredential, sessionId: session.id, schemaVersion: 1, events: [old, url] });
    expect(r.rejected).toEqual([{ eventId: "e-1", reason: "OUTSIDE_SESSION_AUTHORITY" }]);
    expect(getDb().activity[session.id].find((x) => x.kind === "DOMAIN")?.label).toBe("figma.com");
    expect(domainOnly("drive.google.com/drive/u/0")).toBe("drive.google.com");
  });

  it("accepts nothing after stop and a revoked device cannot start another session", async () => {
    const { deviceCredential, deviceId } = await enrollAli();
    const { session } = await post<{ session: { id: string } }>("/agent/sessions", { deviceCredential });
    await post(`/agent/sessions/${session.id}/stop`, { deviceCredential });
    const late = ev(1, { start: new Date(Date.now() + 5 * 60000).toISOString() });
    const r = await post<BatchResult>("/agent/batches", { deviceCredential, sessionId: session.id, schemaVersion: 1, events: [late] });
    expect(r.accepted).toEqual([]);
    getDb().devices.find((d) => d.id === deviceId)!.status = "REVOKED";
    await expectError(post("/agent/sessions", { deviceCredential }), "AUTH_REQUIRED");
  });

  it("the kill switch stops collection at the next lease refresh", async () => {
    const { deviceCredential } = await enrollAli();
    const { session } = await post<{ session: { id: string } }>("/agent/sessions", { deviceCredential });
    getDb().sim.agentKillSwitch = true;
    const lease = await post<{ collect: boolean; reason: string }>(`/agent/sessions/${session.id}/lease`, { deviceCredential });
    expect(lease).toMatchObject({ collect: false, reason: "KILL_SWITCH" });
    await expectError(post("/agent/sessions", { deviceCredential }), "POLICY_BLOCKED");
  });
});
