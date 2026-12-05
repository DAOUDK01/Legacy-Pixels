/**
 * Owner analytics routes, computed from the mock datastore with the same definitions as the API
 * (app/Domain/Performance/Analytics.php): approval credits = APPROVE review decisions, undated tasks
 * are never late, attendance comes from the daily attendance computation.
 */
import type * as T from "@/lib/types";
import { addDays, businessDate, daysBetween } from "@/lib/time";
import type {
  AnalyticsDay, AnalyticsOverview, AnalyticsRange, AnalyticsReview, AnalyticsTask, EmployeeAnalytics, EmployeeIdentity, EmployeeRow, Kpi, KpiKey, SeriesPoint,
} from "@/lib/api/analytics";
import type { MockDb } from "../db";
import { fail, requirePerm, rolesForUser, validation, type MockReq } from "../helpers";
import { route } from "../routes";
import { computeDaily } from "./workforce";

const MAX_DAYS = 366;
const DAILY_MAX_DAYS = 90;
const OPEN: T.TaskState[] = ["ASSIGNED", "IN_PROGRESS", "REVISION_REQUESTED", "BLOCKED"];

type Metrics = Record<
  "completed" | "points" | "onTime" | "dated" | "creditedMin" | "loggedMin" | "approvedLogMin" | "activeMin" | "present" | "late" | "absent" | "leave" | "qualitySum" | "qualityN" | "reviews" | "revisions",
  number
>;
const zero = (): Metrics => ({
  completed: 0, points: 0, onTime: 0, dated: 0, creditedMin: 0, loggedMin: 0, approvedLogMin: 0, activeMin: 0,
  present: 0, late: 0, absent: 0, leave: 0, qualitySum: 0, qualityN: 0, reviews: 0, revisions: 0,
});
const merge = (a: Metrics, b: Metrics): Metrics => {
  const out = { ...a };
  for (const k of Object.keys(b) as (keyof Metrics)[]) out[k] += b[k];
  return out;
};
const round = (v: number, d = 2) => Math.round(v * 10 ** d) / 10 ** d;

interface Period {
  from: string;
  to: string;
  days: number;
  step: number;
  prevFrom: string;
  prevTo: string;
  teamId: string | null;
}

const DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
const validDate = (s: string) => DATE_RE.test(s) && !Number.isNaN(new Date(`${s}T12:00:00Z`).getTime()) && new Date(`${s}T12:00:00Z`).toISOString().slice(0, 10) === s;

export function analyticsPeriod(db: MockDb, query: Record<string, string>): Period {
  const today = businessDate(new Date(), db.organization.timezone);
  const errors: Record<string, string> = {};
  const read = (key: string): string | null => {
    const v = (query[key] ?? "").trim();
    if (!v) return null;
    if (!validDate(v)) {
      errors[key] = "Use a date like 2026-01-31.";
      return null;
    }
    return v;
  };
  const to = read("to") ?? today;
  const from = read("from") ?? addDays(to, -29);
  const teamId = (query.teamId ?? "").trim() || null;
  if (teamId && !db.teams.some((t) => t.id === teamId)) errors.teamId = "Choose a team from the list.";
  if (!Object.keys(errors).length && from > to) errors.to = "The end date must not be before the start date.";
  if (!Object.keys(errors).length && daysBetween(from, to) + 1 > MAX_DAYS) errors.from = `Choose a range of at most ${MAX_DAYS} days.`;
  if (Object.keys(errors).length) validation(errors);
  const days = daysBetween(from, to) + 1;
  const prevTo = addDays(from, -1);
  return { from, to, days, step: days > DAILY_MAX_DAYS ? 7 : 1, prevFrom: addDays(prevTo, -(days - 1)), prevTo, teamId };
}

function rangeMeta(db: MockDb, p: Period): AnalyticsRange {
  return {
    from: p.from, to: p.to, days: p.days, bucket: p.step === 7 ? "week" : "day",
    previous: { from: p.prevFrom, to: p.prevTo }, timezone: db.organization.timezone, generatedAt: new Date().toISOString(),
  };
}

function roster(db: MockDb, teamId: string | null, from: string): T.Employee[] {
  return db.employees
    .filter((e) => !db.deletedEmployeeIds?.includes(e.id))
    .filter((e) => e.employmentStatus === "ACTIVE" || (e.employmentStatus === "OFFBOARDED" && !!e.endDate && e.endDate >= from))
    .filter((e) => !teamId || e.teamId === teamId)
    .filter((e) => {
      if (!e.userId) return true;
      const roles = rolesForUser(db, e.userId);
      return !(roles.length === 1 && roles[0] === "AUDITOR");
    })
    .sort((a, b) => a.displayName.localeCompare(b.displayName));
}

function identity(db: MockDb, e: T.Employee): EmployeeIdentity {
  return {
    id: e.id, name: e.displayName, employeeCode: e.employeeCode, title: e.title, teamId: e.teamId ?? null,
    team: db.teams.find((t) => t.id === e.teamId)?.name ?? null, avatarColor: e.avatarColor, status: e.employmentStatus,
  };
}

/** Approved review decisions stand in for approval credits in the mock. */
function credits(db: MockDb) {
  return db.reviews
    .filter((r) => r.decision === "APPROVE")
    .map((r) => {
      const task = db.tasks.find((t) => t.id === r.taskId);
      const sub = db.submissions.find((s) => s.id === r.submissionId);
      return task ? { review: r, task, employeeId: sub?.authorId ?? task.assigneeId } : null;
    })
    .filter((c): c is { review: T.ReviewDecision; task: T.Task; employeeId: string | undefined } => !!c && !!c.employeeId);
}

/**
 * First business date with attendance evidence. Like the API (which only has materialized daily rows
 * from then on), days before it carry no attendance; skipping them keeps long ranges fast in the browser.
 */
function attendanceStart(db: MockDb): string {
  let first: string | undefined;
  for (const e of db.attendanceEvents) if (!first || e.occurredAt < first) first = e.occurredAt;
  return first ? addDays(businessDate(first, db.organization.timezone), -1) : "9999-12-31";
}

/** Daily raw metrics: employeeId -> date -> metrics. */
function daily(db: MockDb, ids: Set<string>, from: string, to: string): { byEmployee: Map<string, Map<string, Metrics>>; tracking: boolean } {
  const tz = db.organization.timezone;
  const today = businessDate(new Date(), tz);
  const out = new Map<string, Map<string, Metrics>>();
  const add = (id: string, date: string, part: Partial<Metrics>) => {
    if (!ids.has(id) || date < from || date > to) return;
    const days = out.get(id) ?? new Map<string, Metrics>();
    out.set(id, days);
    days.set(date, merge(days.get(date) ?? zero(), { ...zero(), ...part }));
  };

  for (const c of credits(db)) {
    const date = businessDate(c.review.decidedAt, tz);
    const dated = !!c.task.dueAt;
    add(c.employeeId!, date, {
      completed: 1, points: Number(c.task.baselinePoints),
      dated: dated ? 1 : 0, onTime: dated && c.review.decidedAt <= c.task.dueAt! ? 1 : 0,
    });
  }
  for (const r of db.reviews) {
    const sub = db.submissions.find((s) => s.id === r.submissionId);
    if (!sub) continue;
    const q = r.weightedQuality != null ? Number(r.weightedQuality) : null;
    add(sub.authorId, businessDate(r.decidedAt, tz), {
      reviews: 1, revisions: r.decision === "REQUEST_REVISION" ? 1 : 0, qualitySum: q ?? 0, qualityN: q == null ? 0 : 1,
    });
  }
  const last = to < today ? to : today;
  const first = from > attendanceStart(db) ? from : attendanceStart(db);
  for (const id of ids) {
    for (let d = first; d <= last; d = addDays(d, 1)) {
      const day = computeDaily(db, id, d);
      const present = ["PRESENT", "LATE", "INCOMPLETE"].includes(day.status);
      add(id, d, {
        creditedMin: day.creditedMinutes,
        present: present ? 1 : 0,
        late: present && (day.status === "LATE" || day.flags.some((f) => f.startsWith("Late by"))) ? 1 : 0,
        leave: day.status === "LEAVE" ? 1 : 0,
        absent: (day.status === "ABSENT" || day.status === "UNKNOWN") && !day.provisional ? 1 : 0,
      });
    }
  }
  for (const l of db.workLogs) {
    if (l.status === "REJECTED") continue;
    add(l.employeeId, l.businessDate, { loggedMin: l.durationMinutes, approvedLogMin: l.status === "APPROVED" ? l.approvedMinutes ?? 0 : 0 });
  }
  let tracking = false;
  for (const s of db.sessions) {
    const date = businessDate(s.startedAt, tz);
    if (!ids.has(s.employeeId) || date < from || date > to) continue;
    tracking = true;
    add(s.employeeId, date, { activeMin: s.activeMinutes });
  }
  return { byEmployee: out, tracking };
}

function total(days: Iterable<Metrics> | undefined): Metrics {
  let t = zero();
  for (const m of days ?? []) t = merge(t, m);
  return t;
}

function derive(t: Metrics, tracking: boolean) {
  const scheduled = t.present + t.absent;
  return {
    tasksCompleted: t.completed,
    pointsAccepted: round(t.points),
    onTimeRate: t.dated > 0 ? round((t.onTime / t.dated) * 100, 1) : null,
    avgQuality: t.qualityN > 0 ? round(t.qualitySum / t.qualityN, 1) : null,
    reviews: t.reviews,
    revisions: t.revisions,
    hoursWorked: round(t.creditedMin / 60, 1),
    hoursLogged: round(t.loggedMin / 60, 1),
    approvedLogHours: round(t.approvedLogMin / 60, 1),
    activeHours: tracking ? round(t.activeMin / 60, 1) : null,
    presentDays: t.present,
    lateDays: t.late,
    absentDays: t.absent,
    leaveDays: t.leave,
    attendanceRate: scheduled > 0 ? round((t.present / scheduled) * 100, 1) : null,
  };
}

function buckets(p: Period): { start: string; end: string }[] {
  const out: { start: string; end: string }[] = [];
  for (let d = p.from; d <= p.to; d = addDays(d, p.step)) {
    const end = addDays(d, p.step - 1);
    out.push({ start: d, end: end > p.to ? p.to : end });
  }
  return out;
}

function bucketize(days: Map<string, Metrics> | undefined, p: Period, tracking: boolean): SeriesPoint[] {
  const bs = buckets(p);
  const raw = bs.map(() => zero());
  for (const [date, m] of days ?? []) {
    const i = Math.floor(daysBetween(p.from, date) / p.step);
    if (i >= 0 && i < raw.length) raw[i] = merge(raw[i], m);
  }
  return raw.map((m, i) => {
    const d = derive(m, tracking);
    return {
      ...bs[i], tasksCompleted: d.tasksCompleted, points: d.pointsAccepted, hoursWorked: d.hoursWorked, hoursLogged: d.hoursLogged,
      activeHours: d.activeHours, onTimeRate: d.onTimeRate, avgQuality: d.avgQuality,
    };
  });
}

/** Tasks in play for the range (same rule as the API). */
function tasksInRange(db: MockDb, employeeId: string, from: string, to: string): T.Task[] {
  const tz = db.organization.timezone;
  const creditedInRange = new Set(
    credits(db).filter((c) => { const d = businessDate(c.review.decidedAt, tz); return d >= from && d <= to; }).map((c) => c.task.id),
  );
  return db.tasks.filter((t) => {
    if (t.assigneeId !== employeeId || t.state === "DRAFT" || t.state === "CANCELLED") return false;
    if ([...OPEN, "SUBMITTED"].includes(t.state)) return true;
    if (t.dueAt) {
      const due = businessDate(t.dueAt, tz);
      if (due >= from && due <= to) return true;
    }
    return creditedInRange.has(t.id);
  });
}

function taskCounts(db: MockDb, employeeId: string, from: string, to: string): { assigned: number; overdue: number } {
  const tasks = tasksInRange(db, employeeId, from, to);
  const endInstant = Math.min(Date.now(), new Date(`${addDays(to, 1)}T00:00:00Z`).getTime());
  return { assigned: tasks.length, overdue: tasks.filter((t) => OPEN.includes(t.state) && !!t.dueAt && new Date(t.dueAt).getTime() < endInstant).length };
}

function latestScore(db: MockDb, employeeId: string, to: string): T.ScoreSnapshot | undefined {
  return db.scores
    .filter((s) => s.employeeId === employeeId && s.periodStart <= to)
    .sort((a, b) => b.periodEnd.localeCompare(a.periodEnd) || b.computedAt.localeCompare(a.computedAt))[0];
}
const scoreValue = (s: T.ScoreSnapshot) => (s.override?.score ?? s.weightedScore ?? null);

function kpis(cur: Metrics, prev: Metrics, tracking: boolean, assigned: [number, number]): Partial<Record<KpiKey, Kpi>> {
  const c = derive(cur, tracking);
  const p = derive(prev, tracking);
  const keys = ["tasksCompleted", "pointsAccepted", "onTimeRate", "avgQuality", "hoursWorked", "hoursLogged", "approvedLogHours", "activeHours", "attendanceRate", "lateDays", "absentDays", "revisions"] as const;
  const out: Partial<Record<KpiKey, Kpi>> = {};
  for (const k of keys) out[k] = { value: c[k], previous: p[k] };
  out.tasksAssigned = { value: assigned[0], previous: assigned[1] };
  return out;
}

export function overview(db: MockDb, p: Period): AnalyticsOverview {
  const people = roster(db, p.teamId, p.from);
  const ids = new Set(people.map((e) => e.id));
  const cur = daily(db, ids, p.from, p.to);
  const prev = daily(db, ids, p.prevFrom, p.prevTo);
  const tracking = cur.tracking || prev.tracking;

  const orgDaily = new Map<string, Metrics>();
  let assigned = 0;
  let prevAssigned = 0;
  let overdue = 0;
  const rows: EmployeeRow[] = people.map((e) => {
    const days = cur.byEmployee.get(e.id);
    for (const [date, m] of days ?? []) orgDaily.set(date, merge(orgDaily.get(date) ?? zero(), m));
    const t = derive(total(days?.values()), tracking);
    const counts = taskCounts(db, e.id, p.from, p.to);
    assigned += counts.assigned;
    overdue += counts.overdue;
    prevAssigned += taskCounts(db, e.id, p.prevFrom, p.prevTo).assigned;
    const per = bucketize(days, p, tracking);
    const s = latestScore(db, e.id, p.to);
    return {
      ...identity(db, e),
      tasksAssigned: counts.assigned, tasksCompleted: t.tasksCompleted, tasksOverdue: counts.overdue, points: t.pointsAccepted,
      onTimeRate: t.onTimeRate, avgQuality: t.avgQuality, reviews: t.reviews, presentDays: t.presentDays, lateDays: t.lateDays,
      absentDays: t.absentDays, leaveDays: t.leaveDays, attendanceRate: t.attendanceRate, creditedHours: t.hoursWorked,
      loggedHours: t.hoursLogged, approvedLogHours: t.approvedLogHours, activeHours: t.activeHours,
      score: s ? scoreValue(s) : null, scoreStatus: s?.status ?? null,
      trend: per.map((b) => b.points),
      trends: { tasksCompleted: per.map((b) => b.tasksCompleted), hoursWorked: per.map((b) => b.hoursWorked), hoursLogged: per.map((b) => b.hoursLogged), onTimeRate: per.map((b) => b.onTimeRate) },
    };
  });
  rows.sort((a, b) => b.points - a.points || b.tasksCompleted - a.tasksCompleted || a.name.localeCompare(b.name));

  const all = (m: Map<string, Map<string, Metrics>>) => total([...m.values()].flatMap((d) => [...d.values()]));
  return {
    range: rangeMeta(db, p),
    teamId: p.teamId,
    trackingAvailable: tracking,
    kpis: {
      ...kpis(all(cur.byEmployee), all(prev.byEmployee), tracking, [assigned, prevAssigned]),
      employees: { value: rows.length, previous: null },
      overdueTasks: { value: overdue, previous: null },
    },
    series: bucketize(orgDaily, p, tracking),
    employees: rows,
    teams: [...db.teams].sort((a, b) => a.name.localeCompare(b.name)).map((t) => ({ id: t.id, name: t.name })),
  };
}

export function employeeAnalytics(db: MockDb, id: string, p: Period): EmployeeAnalytics {
  const e = db.employees.find((x) => x.id === id && !db.deletedEmployeeIds?.includes(x.id) && x.employmentStatus !== "INVITED");
  if (!e) return fail(404, "NOT_FOUND", "Employee not found.");
  const tz = db.organization.timezone;
  const today = businessDate(new Date(), tz);
  const ids = new Set([e.id]);
  const cur = daily(db, ids, p.from, p.to);
  const prev = daily(db, ids, p.prevFrom, p.prevTo);
  const tracking = cur.tracking || prev.tracking;
  const counts = taskCounts(db, e.id, p.from, p.to);
  const inRange = (iso: string) => { const d = businessDate(iso, tz); return d >= p.from && d <= p.to; };

  const myCredits = credits(db).filter((c) => c.employeeId === e.id && inRange(c.review.decidedAt));
  const tasks: AnalyticsTask[] = tasksInRange(db, e.id, p.from, p.to)
    .sort((a, b) => (a.dueAt ? 0 : 1) - (b.dueAt ? 0 : 1) || (a.dueAt ?? "").localeCompare(b.dueAt ?? ""))
    .map((t) => {
      const c = myCredits.find((x) => x.task.id === t.id);
      return {
        id: t.id, title: t.title, projectId: t.projectId, project: db.projects.find((x) => x.id === t.projectId)?.name ?? "—",
        state: t.state, dueAt: t.dueAt, points: Number(t.baselinePoints), approvedAt: c?.review.decidedAt ?? null,
        onTime: c && t.dueAt ? c.review.decidedAt <= t.dueAt : null,
        overdue: OPEN.includes(t.state) && !!t.dueAt && new Date(t.dueAt).getTime() < Date.now(),
        quality: c?.review.weightedQuality != null ? Number(c.review.weightedQuality) : null,
      };
    });

  const reviews: AnalyticsReview[] = db.reviews
    .map((r) => ({ r, sub: db.submissions.find((s) => s.id === r.submissionId) }))
    .filter(({ r, sub }) => sub?.authorId === e.id && inRange(r.decidedAt))
    .sort((a, b) => b.r.decidedAt.localeCompare(a.r.decidedAt))
    .map(({ r, sub }) => ({
      id: r.id, taskId: r.taskId, task: db.tasks.find((t) => t.id === r.taskId)?.title ?? "—", submission: sub!.sequence,
      decision: r.decision as AnalyticsReview["decision"], quality: r.weightedQuality != null ? Number(r.weightedQuality) : null,
      rubricScores: (r.rubricScores as Record<string, number> | undefined) ?? null,
      reviewer: db.employees.find((x) => x.id === r.reviewerId)?.displayName ?? "—", decidedAt: r.decidedAt,
    }));

  const attendance: AnalyticsDay[] = [];
  for (let d = p.from > attendanceStart(db) ? p.from : attendanceStart(db); d <= (p.to < today ? p.to : today); d = addDays(d, 1)) {
    const day = computeDaily(db, e.id, d);
    const lateFlag = day.flags.map((f) => /Late by (\d+)m/.exec(f)).find(Boolean);
    attendance.push({
      date: d, status: day.status, creditedMinutes: day.creditedMinutes, scheduledMinutes: day.scheduledMinutes,
      lateMinutes: lateFlag ? Number(lateFlag[1]) : 0, provisional: day.provisional,
    });
  }

  const s = latestScore(db, e.id, p.to);
  return {
    employee: identity(db, e),
    range: rangeMeta(db, p),
    trackingAvailable: tracking,
    kpis: {
      ...kpis(total(cur.byEmployee.get(e.id)?.values()), total(prev.byEmployee.get(e.id)?.values()), tracking, [counts.assigned, taskCounts(db, e.id, p.prevFrom, p.prevTo).assigned]),
      overdueTasks: { value: counts.overdue, previous: null },
    },
    series: bucketize(cur.byEmployee.get(e.id), p, tracking),
    tasks,
    reviews,
    attendance,
    score: s ? {
      periodStart: s.periodStart, periodEnd: s.periodEnd, score: scoreValue(s), status: s.status, coverage: s.coverageWeight,
      components: s.components.map((c) => ({ key: c.key, label: c.label, weight: c.weight, value: c.value })),
    } : null,
  };
}

export const analyticsRoutes = [
  route("GET", "/analytics/overview", (req: MockReq) => {
    requirePerm(req.me, "analytics.read");
    return overview(req.db, analyticsPeriod(req.db, req.query));
  }),
  route("GET", "/analytics/employees/:id", (req: MockReq) => {
    requirePerm(req.me, "analytics.read");
    return employeeAnalytics(req.db, req.params.id, analyticsPeriod(req.db, req.query));
  }),
];
