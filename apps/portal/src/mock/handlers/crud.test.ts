import { describe, expect, it } from "vitest";
import { buildSeed } from "../seed";
import type { MockDb } from "../db";
import { buildMe, MockHttpError, type MockReq } from "../helpers";
import type { RouteDef } from "../routes";
import { adminRoutes } from "./admin";
import { peopleRoutes } from "./people";
import { workRoutes } from "./work";
import { workforceRoutes } from "./workforce";
import { ROLE_PERMISSIONS } from "@/lib/rbac";
import type { RoleKey } from "@/lib/types";

const ROUTES: RouteDef[] = [...adminRoutes, ...peopleRoutes, ...workRoutes, ...workforceRoutes];

function call(db: MockDb, userId: string, method: string, path: string, body: unknown = {}) {
  const now = new Date().toISOString();
  const me = buildMe(db, { userId, authTime: now, expiresAt: now, lastActivity: now })!;
  for (const r of ROUTES) {
    if (r.method !== method) continue;
    const keys: string[] = [];
    const re = new RegExp(`^${r.path.replace(/:([a-zA-Z]+)/g, (_, k) => (keys.push(k), "([^/]+)"))}$`);
    const m = path.match(re);
    if (!m) continue;
    const params = Object.fromEntries(keys.map((k, i) => [k, m[i + 1]]));
    const req: MockReq = { method, path, params, query: {}, body, me, db };
    return r.handler(req) as Record<string, unknown>;
  }
  throw new Error(`no route ${method} ${path}`);
}

const status = (fn: () => unknown) => {
  try {
    fn();
    return 200;
  } catch (e) {
    if (e instanceof MockHttpError) return e.status;
    throw e;
  }
};

describe("owner permissions", () => {
  it("owner holds every permission of every role", () => {
    const owner = new Set(ROLE_PERMISSIONS.OWNER);
    for (const role of Object.keys(ROLE_PERMISSIONS) as RoleKey[]) for (const p of ROLE_PERMISSIONS[role]) expect(owner.has(p)).toBe(true);
  });
});

describe("soft deletes and edits (mock API)", () => {
  it("deletes a project together with its tasks", () => {
    const db = buildSeed();
    const p = db.projects[0];
    const before = db.tasks.filter((t) => t.projectId === p.id).length;
    expect(before).toBeGreaterThan(0);
    expect(call(db, "usr-ayesha", "DELETE", `/projects/${p.id}`, { reason: "duplicate" })).toEqual({ ok: true });
    expect(db.projects.some((x) => x.id === p.id)).toBe(false);
    expect(db.tasks.some((t) => t.projectId === p.id)).toBe(false);
  });

  it("deleting a team leaves its members with no team", () => {
    const db = buildSeed();
    const t = db.teams.find((x) => x.memberIds.length)!;
    const member = t.memberIds[0];
    call(db, "usr-ayesha", "DELETE", `/teams/${t.id}`);
    expect(db.teams.some((x) => x.id === t.id)).toBe(false);
    expect(db.employees.find((e) => e.id === member)?.teamId).toBeUndefined();
  });

  it("refuses to delete yourself or the owner, and hides deleted employees", () => {
    const db = buildSeed();
    expect(status(() => call(db, "usr-ayesha", "DELETE", "/employees/emp-ayesha"))).toBe(422);
    const target = db.employees.find((e) => e.id !== "emp-ayesha" && e.employmentStatus === "ACTIVE")!;
    call(db, "usr-ayesha", "DELETE", `/employees/${target.id}`);
    expect(status(() => call(db, "usr-ayesha", "GET", `/employees/${target.id}`))).toBe(404);
    expect(db.users.find((u) => u.id === target.userId)?.status).not.toBe("ACTIVE");
  });

  it("edits and deletes holidays and refuses to delete an assigned asset", () => {
    const db = buildSeed();
    const h = db.holidays[0];
    call(db, "usr-ayesha", "PATCH", `/holidays/${h.id}`, { name: "Renamed" });
    expect(db.holidays.find((x) => x.id === h.id)?.name).toBe("Renamed");
    call(db, "usr-ayesha", "DELETE", `/holidays/${h.id}`);
    expect(db.holidays.some((x) => x.id === h.id)).toBe(false);
    const assigned = db.assets.find((a) => a.state === "ASSIGNED");
    if (assigned) expect(status(() => call(db, "usr-ayesha", "DELETE", `/assets/${assigned.id}`))).toBe(409);
  });

  it("only drafts are editable; approved policies can't be deleted", () => {
    const db = buildSeed();
    const draft = db.policies.find((p) => p.status === "DRAFT")!;
    call(db, "usr-ayesha", "PATCH", `/policies/${draft.id}`, { config: { screenshotsDays: 14 } });
    expect(db.policies.find((p) => p.id === draft.id)?.config).toEqual({ screenshotsDays: 14 });
    const approved = db.policies.find((p) => p.status === "APPROVED")!;
    expect(status(() => call(db, "usr-ayesha", "PATCH", `/policies/${approved.id}`, { title: "x" }))).toBe(409);
    expect(status(() => call(db, "usr-ayesha", "DELETE", `/policies/${approved.id}`))).toBe(409);
    call(db, "usr-ayesha", "DELETE", `/policies/${draft.id}`);
    expect(db.policies.some((p) => p.id === draft.id)).toBe(false);
  });

  it("owner capability grants add permissions to the holder", () => {
    const db = buildSeed();
    const user = db.users.find((u) => u.status === "ACTIVE" && u.id !== "usr-ayesha" && !buildMe(db, { userId: u.id, authTime: "", expiresAt: "", lastActivity: "" })?.permissions.includes("compensation.read:organization"))!;
    const today = new Date().toISOString().slice(0, 10);
    call(db, "usr-ayesha", "POST", "/capability-grants", { userId: user.id, permission: "compensation.read:organization", validFrom: today, reason: "Payroll cover" });
    const me = buildMe(db, { userId: user.id, authTime: "", expiresAt: "", lastActivity: "" })!;
    expect(me.permissions).toContain("compensation.read:organization");
    expect(status(() => call(db, user.id, "GET", "/capability-grants"))).toBe(403);
  });
});

describe("logins created by an administrator (mock API)", () => {
  it("creates an active login that must change its password, and resets passwords", () => {
    const db = buildSeed();
    const created = call(db, "usr-sana", "POST", "/accounts", { email: "noor@legacypixels.test", displayName: "Noor Fatima", role: "EMPLOYEE", teamId: "team-design" }) as {
      user: { id: string; status: string; roles: string[] }; password: string; signInUrl: string; employee: { displayName: string } | null;
    };
    expect(created.user.status).toBe("ACTIVE");
    expect(created.user.roles).toEqual(["EMPLOYEE"]);
    expect(created.employee?.displayName).toBe("Noor Fatima");
    expect(created.password).toMatch(/^[a-z2-9]{4}-[a-z2-9]{5}-[a-z2-9]{5}$/);
    expect(created.signInUrl).toMatch(/\/login\/$/);
    const now = new Date().toISOString();
    expect(buildMe(db, { userId: created.user.id, authTime: now, expiresAt: now, lastActivity: now })?.mustChangePassword).toBe(true);

    expect(status(() => call(db, "usr-sana", "POST", "/accounts", { email: "priv@legacypixels.test", displayName: "Priv", role: "ADMIN" }))).toBe(403);
    expect(status(() => call(db, "usr-sana", "POST", "/accounts", { email: "ali@legacypixels.test", displayName: "Ali", role: "EMPLOYEE" }))).toBe(400);

    const reset = call(db, "usr-sana", "POST", "/users/usr-ali/password", {}) as { password: string; email: string };
    expect(reset.email).toBe("ali@legacypixels.test");
    expect(reset.password).toHaveLength(16);
    expect(status(() => call(db, "usr-sana", "POST", "/users/usr-bilal/password", {}))).toBe(403);
    expect(status(() => call(db, "usr-sana", "POST", "/users/usr-sana/password", {}))).toBe(422);
  });
});

describe("optional task fields (mock API)", () => {
  it("creates an empty task in the General tasks project, and defaults the reviewer on assignment", () => {
    const db = buildSeed();
    const created = call(db, "usr-hamza", "POST", "/tasks", {});
    const task = db.tasks.find((t) => t.id === created.id)!;
    const general = db.projects.find((p) => p.code === "GENERAL")!;
    expect(task).toMatchObject({ projectId: general.id, title: "Untitled task", baselinePoints: "0.00", dueAt: null, state: "DRAFT" });
    call(db, "usr-hamza", "POST", "/tasks", {});
    expect(db.projects.filter((p) => p.code === "GENERAL")).toHaveLength(1);

    const assigned = call(db, "usr-hamza", "POST", "/tasks", { assigneeId: "emp-ali", assignNow: true });
    expect(db.tasks.find((t) => t.id === assigned.id)).toMatchObject({ state: "ASSIGNED", reviewerId: general.managerId });
    expect(status(() => call(db, "usr-hamza", "POST", "/tasks", { baselinePoints: "1.234" }))).toBe(400);
  });
});
