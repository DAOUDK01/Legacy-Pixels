/** Owner analytics (GET /analytics/overview, GET /analytics/employees/:id). Requires `analytics.read`. */

export interface AnalyticsRange {
  from: string;
  to: string;
  days: number;
  /** Daily buckets up to 90 days, weekly beyond. */
  bucket: "day" | "week";
  previous: { from: string; to: string };
  timezone: string;
  generatedAt: string;
}

/** A KPI for the range and for the previous equal-length range (null when not comparable). */
export interface Kpi {
  value: number | null;
  previous: number | null;
}

export type KpiKey =
  | "tasksCompleted" | "pointsAccepted" | "onTimeRate" | "avgQuality" | "hoursWorked" | "hoursLogged" | "approvedLogHours"
  | "activeHours" | "attendanceRate" | "lateDays" | "absentDays" | "revisions" | "tasksAssigned" | "overdueTasks" | "employees";

export interface SeriesPoint {
  start: string;
  end: string;
  tasksCompleted: number;
  points: number;
  hoursWorked: number;
  hoursLogged: number;
  activeHours: number | null;
  onTimeRate: number | null;
  avgQuality: number | null;
}

export type SeriesMetric = "points" | "tasksCompleted" | "hoursWorked" | "hoursLogged" | "activeHours" | "onTimeRate" | "avgQuality";

export interface EmployeeIdentity {
  id: string;
  name: string;
  employeeCode: string;
  title: string;
  teamId: string | null;
  team: string | null;
  avatarColor: string;
  status: string;
}

export interface EmployeeRow extends EmployeeIdentity {
  tasksAssigned: number;
  tasksCompleted: number;
  tasksOverdue: number;
  points: number;
  onTimeRate: number | null;
  avgQuality: number | null;
  reviews: number;
  presentDays: number;
  lateDays: number;
  absentDays: number;
  leaveDays: number;
  attendanceRate: number | null;
  creditedHours: number;
  loggedHours: number;
  approvedLogHours: number;
  activeHours: number | null;
  score: number | null;
  scoreStatus: string | null;
  /** Accepted points per bucket. */
  trend: number[];
  trends: { tasksCompleted: number[]; hoursWorked: number[]; hoursLogged: number[]; onTimeRate: (number | null)[] };
}

export interface AnalyticsOverview {
  range: AnalyticsRange;
  teamId: string | null;
  trackingAvailable: boolean;
  kpis: Partial<Record<KpiKey, Kpi>>;
  series: SeriesPoint[];
  employees: EmployeeRow[];
  teams: { id: string; name: string }[];
}

export interface AnalyticsTask {
  id: string;
  title: string;
  projectId: string;
  project: string;
  state: string;
  dueAt: string | null;
  points: number;
  approvedAt: string | null;
  onTime: boolean | null;
  overdue: boolean;
  quality: number | null;
}

export interface AnalyticsReview {
  id: string;
  taskId: string;
  task: string;
  submission: number;
  decision: "APPROVE" | "REQUEST_REVISION";
  quality: number | null;
  rubricScores: Record<string, number> | null;
  reviewer: string;
  decidedAt: string;
}

export interface AnalyticsDay {
  date: string;
  status: string;
  creditedMinutes: number;
  scheduledMinutes: number;
  lateMinutes: number;
  provisional: boolean;
}

export interface AnalyticsScore {
  periodStart: string;
  periodEnd: string;
  score: number | null;
  status: string;
  coverage: number;
  components: { key: string; label: string; weight: number | null; value: number | null }[];
}

export interface EmployeeAnalytics {
  employee: EmployeeIdentity;
  range: AnalyticsRange;
  trackingAvailable: boolean;
  kpis: Partial<Record<KpiKey, Kpi>>;
  series: SeriesPoint[];
  tasks: AnalyticsTask[];
  reviews: AnalyticsReview[];
  attendance: AnalyticsDay[];
  score: AnalyticsScore | null;
}
