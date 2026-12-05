import { describe, expect, it } from "vitest";
import { buildSeed } from "../seed";
import type { MockDb } from "../db";
import { buildMe, MockHttpError, type MockReq } from "../helpers";
import { analyticsRoutes } from "./analytics";
import type { AnalyticsOverview, EmployeeAnalytics } from "@/lib/api/analytics";
import { addDays, businessDate } from "@/lib/time";

function call<R>(db: MockDb, persona: string, path: string, query: Record<string, string> = {}): R {
  const now = new Date().toISOString();
  const me = buildMe(db, { userId: `usr-${persona}`, authTime: now, expiresAt: now, lastActivity: now })!;
  const [overview, employee] = analyticsRoutes;
  const m = /^\/analytics\/employees\/([^/]+)$/.exec(path);
  const req: MockReq = { method: "GET", path, params: m ? { id: m[1] } : {}, query, body: {}, me, db };
  return (m ? employee : overview).handler(req) as R;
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

describe("analytics (mock API)", () => {
  const db = buildSeed();
  const today = businessDate(new Date(), db.organization.timezone);

  it("is owner-only by default", () => {
    expect(status(() => call(db, "ayesha", "/analytics/overview"))).toBe(200);
    for (const p of ["bilal", "sana", "hamza", "ali"]) expect(status(() => call(db, p, "/analytics/overview"))).toBe(403);
  });

  it("returns the overview shape with KPIs, a daily series and one row per active employee", () => {
    const o = call<AnalyticsOverview>(db, "ayesha", "/analytics/overview");
    expect(o.range).toMatchObject({ from: addDays(today, -29), to: today, days: 30, bucket: "day" });
    expect(o.range.previous).toEqual({ from: addDays(today, -59), to: addDays(today, -30) });
    expect(o.series).toHaveLength(30);
    expect(Object.keys(o.series[0]).sort()).toEqual(["activeHours", "avgQuality", "end", "hoursLogged", "hoursWorked", "onTimeRate", "points", "start", "tasksCompleted"].sort());
    expect(o.kpis.tasksCompleted).toEqual({ value: 3, previous: 2 });
    expect(o.kpis.pointsAccepted).toEqual({ value: 18, previous: 16 });
    expect(o.kpis.onTimeRate?.value).toBe(100);
    expect(o.kpis.employees?.value).toBe(10);
    expect(o.employees.map((e) => e.name)).not.toContain("Kamran Shah");
    const ali = o.employees.find((e) => e.id === "emp-ali")!;
    expect(o.employees[0].id).toBe("emp-ali");
    expect(ali).toMatchObject({ team: "Design", tasksCompleted: 1, points: 8, onTimeRate: 100, avgQuality: 87.5, reviews: 2 });
    expect(ali.trend).toHaveLength(30);
    expect(ali.trend.reduce((a, b) => a + b, 0)).toBe(8);
    expect(o.series.reduce((a, b) => a + b.points, 0)).toBe(18);
    expect(o.teams.map((t) => t.name)).toEqual(["Design", "Operations", "Video & Motion"]);
  });

  it("filters by team, buckets long ranges by week and validates the range", () => {
    const video = call<AnalyticsOverview>(db, "ayesha", "/analytics/overview", { teamId: "team-video" });
    expect(video.employees.map((e) => e.name).sort()).toEqual(["Hira Aslam", "Usman Tariq"]);
    const long = call<AnalyticsOverview>(db, "ayesha", "/analytics/overview", { from: addDays(today, -120), to: today });
    expect(long.range.bucket).toBe("week");
    expect(long.series).toHaveLength(18);
    expect(status(() => call(db, "ayesha", "/analytics/overview", { from: "2026-03-10", to: "2026-03-01" }))).toBe(400);
    expect(status(() => call(db, "ayesha", "/analytics/overview", { from: "2025-01-01", to: "2026-03-01" }))).toBe(400);
    expect(status(() => call(db, "ayesha", "/analytics/overview", { from: "2026-02-30" }))).toBe(400);
  });

  it("drills down into one employee", () => {
    const d = call<EmployeeAnalytics>(db, "ayesha", "/analytics/employees/emp-ali");
    expect(d.employee.name).toBe("Ali Hassan");
    expect(d.series).toHaveLength(30);
    const logo = d.tasks.find((t) => t.id === "tsk-logo")!;
    expect(logo).toMatchObject({ onTime: true, quality: 87.5, state: "APPROVED" });
    expect(d.reviews.map((r) => r.decision)).toEqual(["APPROVE", "REQUEST_REVISION"]);
    expect(d.attendance.length).toBeGreaterThan(0);
    expect(d.score?.components.map((c) => c.key)).toEqual(["A", "O", "Q", "D", "L"]);
    expect(status(() => call(db, "ayesha", "/analytics/employees/emp-nobody"))).toBe(404);
  });
});
