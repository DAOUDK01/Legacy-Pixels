"use client";

import { Suspense, useCallback, useEffect, useMemo, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { ArrowDown, ArrowUp, ChevronsUpDown, GitCompareArrows, Search, X } from "lucide-react";
import { useApiQuery, useMe } from "@/lib/api/hooks";
import type { AnalyticsOverview, EmployeeRow, SeriesMetric } from "@/lib/api/analytics";
import { addDays, businessDate, daysBetween, DEFAULT_TZ, fmtDate } from "@/lib/time";
import {
  Avatar, Badge, Button, Card, CardBody, CardHeader, EmptyState, Field, Input, LoadingState, PageHeader, QueryState, Select, Table, TBody, TD, TH, THead, TR, cn,
} from "@/components/ui";
import { LineChart, SERIES_COLORS, Sparkline, VIZ_VARS } from "@/components/analytics/charts";
import { KpiGrid, SERIES_METRICS, Segmented, fmtHours, fmtNum, fmtPct, metricDef } from "@/components/analytics/kpis";
import { EmployeePanel } from "@/components/analytics/EmployeePanel";

export default function AnalyticsPage() {
  return (
    <Suspense fallback={<LoadingState rows={8} />}>
      <Analytics />
    </Suspense>
  );
}

/* ------------------------------------------------------------------ range presets */

type Preset = "7d" | "30d" | "90d" | "month" | "lastmonth" | "custom";
const PRESETS: { value: Preset; label: string }[] = [
  { value: "7d", label: "7 days" },
  { value: "30d", label: "30 days" },
  { value: "90d", label: "90 days" },
  { value: "month", label: "This month" },
  { value: "lastmonth", label: "Last month" },
  { value: "custom", label: "Custom" },
];

function presetRange(preset: Preset, today: string): { from: string; to: string } | null {
  const monthStart = `${today.slice(0, 7)}-01`;
  switch (preset) {
    case "7d":
      return { from: addDays(today, -6), to: today };
    case "30d":
      return { from: addDays(today, -29), to: today };
    case "90d":
      return { from: addDays(today, -89), to: today };
    case "month":
      return { from: monthStart, to: today };
    case "lastmonth": {
      const end = addDays(monthStart, -1);
      return { from: `${end.slice(0, 7)}-01`, to: end };
    }
    default:
      return null;
  }
}

const COMPARE_METRICS: { value: CompareMetric; label: string }[] = [
  { value: "points", label: "Points" },
  { value: "tasksCompleted", label: "Tasks" },
  { value: "hoursWorked", label: "Hours worked" },
  { value: "hoursLogged", label: "Hours logged" },
  { value: "onTimeRate", label: "On-time %" },
];
type CompareMetric = "points" | "tasksCompleted" | "hoursWorked" | "hoursLogged" | "onTimeRate";

const rowSeries = (r: EmployeeRow, m: CompareMetric): (number | null)[] => (m === "points" ? r.trend : r.trends[m]);

/* ------------------------------------------------------------------ sortable columns */

type SortKey =
  | "name" | "score" | "points" | "tasksCompleted" | "tasksOverdue" | "onTimeRate" | "avgQuality" | "attendanceRate" | "lateDays" | "creditedHours" | "loggedHours" | "activeHours";

const COLUMNS: { key: SortKey; label: string; title?: string; render: (r: EmployeeRow) => string; tracking?: boolean }[] = [
  { key: "score", label: "Score", title: "Latest productivity score snapshot", render: (r) => fmtNum(r.score) },
  { key: "points", label: "Points", title: "Accepted output points", render: (r) => fmtNum(r.points) },
  { key: "tasksCompleted", label: "Done", title: "Tasks approved / tasks in play", render: (r) => `${r.tasksCompleted} / ${r.tasksAssigned}` },
  { key: "tasksOverdue", label: "Overdue", title: "Open tasks past their due date", render: (r) => String(r.tasksOverdue) },
  { key: "onTimeRate", label: "On time", render: (r) => fmtPct(r.onTimeRate) },
  { key: "avgQuality", label: "Quality", title: "Average review quality", render: (r) => fmtNum(r.avgQuality) },
  { key: "attendanceRate", label: "Attendance", title: "Present of scheduled days", render: (r) => fmtPct(r.attendanceRate) },
  { key: "lateDays", label: "Late", title: "Late days", render: (r) => String(r.lateDays) },
  { key: "creditedHours", label: "Worked", title: "Credited attendance hours", render: (r) => fmtHours(r.creditedHours) },
  { key: "loggedHours", label: "Logged", title: "Work-log hours (approved in brackets)", render: (r) => `${fmtHours(r.loggedHours)}` },
  { key: "activeHours", label: "Active", title: "Active tracked hours", render: (r) => fmtHours(r.activeHours), tracking: true },
];

function sortRows(rows: EmployeeRow[], key: SortKey, dir: "asc" | "desc"): EmployeeRow[] {
  const sign = dir === "asc" ? 1 : -1;
  return [...rows].sort((a, b) => {
    if (key === "name") return sign * a.name.localeCompare(b.name);
    const va = a[key] as number | null;
    const vb = b[key] as number | null;
    if (va === null && vb === null) return a.name.localeCompare(b.name);
    if (va === null) return 1; // missing values always last
    if (vb === null) return -1;
    return sign * (va - vb) || a.name.localeCompare(b.name);
  });
}

/* ------------------------------------------------------------------ page */

function Analytics() {
  const params = useSearchParams();
  const router = useRouter();
  const me = useMe();
  const tz = me.data?.organization?.timezone ?? DEFAULT_TZ;
  const today = businessDate(new Date(), tz);

  const initialPreset = (PRESETS.some((p) => p.value === params.get("range")) ? params.get("range") : params.get("from") ? "custom" : "30d") as Preset;
  const [preset, setPreset] = useState<Preset>(initialPreset);
  const [custom, setCustom] = useState({ from: params.get("from") ?? addDays(today, -29), to: params.get("to") ?? today });
  const [team, setTeam] = useState(params.get("team") ?? "");
  const [employee, setEmployee] = useState(params.get("employee") ?? "");
  const [compare, setCompare] = useState<string[]>((params.get("compare") ?? "").split(",").filter(Boolean).slice(0, 4));
  const [metric, setMetric] = useState<SeriesMetric>(metricDef(params.get("metric")).key);
  const [compareMetric, setCompareMetric] = useState<CompareMetric>((COMPARE_METRICS.find((m) => m.value === params.get("cmetric"))?.value ?? "points") as CompareMetric);
  const [q, setQ] = useState(params.get("q") ?? "");
  const [sort, setSort] = useState<{ key: SortKey; dir: "asc" | "desc" }>({ key: (params.get("sort") as SortKey) || "points", dir: params.get("dir") === "asc" ? "asc" : "desc" });

  const range = presetRange(preset, today) ?? custom;
  const customError =
    preset === "custom" && (!custom.from || !custom.to)
      ? "Choose both dates."
      : preset === "custom" && custom.from > custom.to
        ? "The end date must not be before the start date."
        : preset === "custom" && daysBetween(custom.from, custom.to) + 1 > 366
          ? "Choose a range of at most 366 days."
          : null;

  // Keep the URL in sync so any view can be shared or bookmarked.
  useEffect(() => {
    const sp = new URLSearchParams();
    if (preset !== "30d") sp.set("range", preset);
    if (preset === "custom") {
      sp.set("from", custom.from);
      sp.set("to", custom.to);
    }
    if (team) sp.set("team", team);
    if (employee) sp.set("employee", employee);
    if (compare.length) sp.set("compare", compare.join(","));
    if (metric !== "points") sp.set("metric", metric);
    if (compareMetric !== "points") sp.set("cmetric", compareMetric);
    if (q.trim()) sp.set("q", q.trim());
    if (sort.key !== "points" || sort.dir !== "desc") {
      sp.set("sort", sort.key);
      sp.set("dir", sort.dir);
    }
    const qs = sp.toString();
    router.replace(`/analytics${qs ? `?${qs}` : ""}`, { scroll: false });
  }, [preset, custom.from, custom.to, team, employee, compare, metric, compareMetric, q, sort, router]);

  const query = useApiQuery<AnalyticsOverview>(
    customError ? null : "/analytics/overview",
    { from: range.from, to: range.to, teamId: team || undefined },
    { placeholderData: (prev) => prev },
  );
  const data = query.data;
  const previousLabel = `previous ${range.from && range.to && !customError ? daysBetween(range.from, range.to) + 1 : 30} days`;
  const closePanel = useCallback(() => setEmployee(""), []);

  const toggleCompare = (id: string) => setCompare((c) => (c.includes(id) ? c.filter((x) => x !== id) : c.length >= 4 ? c : [...c, id]));

  return (
    <div className={VIZ_VARS}>
      <PageHeader
        title="Analytics"
        description="Track delivery, quality, attendance and time for every employee. Click a person for their full breakdown, or tick up to four people to compare their trends."
      />

      {/* Filters: one row above the charts. */}
      <Card className="mb-5">
        <div className="flex flex-wrap items-end gap-3 px-4 py-3 sm:px-5">
          <div className="min-w-0">
            <p className="mb-1.5 text-xs font-medium text-slate-700 dark:text-slate-300">Date range</p>
            <Segmented label="Date range" value={preset} onChange={setPreset} options={PRESETS} />
          </div>
          {preset === "custom" && (
            <>
              <Field label="From" htmlFor="an-from" className="w-40">
                <Input id="an-from" type="date" value={custom.from} max={custom.to || undefined} onChange={(e) => setCustom((c) => ({ ...c, from: e.target.value }))} invalid={!!customError} />
              </Field>
              <Field label="To" htmlFor="an-to" className="w-40">
                <Input id="an-to" type="date" value={custom.to} min={custom.from || undefined} onChange={(e) => setCustom((c) => ({ ...c, to: e.target.value }))} invalid={!!customError} />
              </Field>
            </>
          )}
          <Field label="Team" htmlFor="an-team" className="w-full sm:w-48">
            <Select id="an-team" value={team} onChange={(e) => setTeam(e.target.value)}>
              <option value="">All teams</option>
              {data?.teams.map((t) => (
                <option key={t.id} value={t.id}>{t.name}</option>
              ))}
            </Select>
          </Field>
          <p className="ml-auto text-xs text-slate-500">
            {customError ?? (
              <>
                {fmtDate(range.from)} – {fmtDate(range.to)}
                {data?.range.bucket === "week" && " · weekly buckets"}
                {query.isFetching && " · updating…"}
              </>
            )}
          </p>
        </div>
      </Card>

      {customError ? (
        <Card><EmptyState title="Adjust the date range" description={customError} /></Card>
      ) : (
        <QueryState query={query} rows={10}>
          {(d) => (
            <div className={cn("space-y-5 transition-opacity", query.isFetching && query.isPlaceholderData && "opacity-60")}>
              <KpiGrid kpis={d.kpis} tracking={d.trackingAvailable} previousLabel={previousLabel} />
              <OrgTrend d={d} metric={metric} setMetric={setMetric} />
              {compare.length > 0 && (
                <CompareCard
                  rows={d.employees}
                  ids={compare}
                  buckets={d.series}
                  metric={compareMetric}
                  setMetric={setCompareMetric}
                  onRemove={toggleCompare}
                  onClear={() => setCompare([])}
                />
              )}
              <Leaderboard
                d={d}
                q={q}
                setQ={setQ}
                sort={sort}
                setSort={setSort}
                compare={compare}
                toggleCompare={toggleCompare}
                onOpen={setEmployee}
              />
            </div>
          )}
        </QueryState>
      )}

      {employee && !customError && <EmployeePanel id={employee} from={range.from} to={range.to} onClose={closePanel} previousLabel={previousLabel} />}
    </div>
  );
}

/* ------------------------------------------------------------------ org trend */

function OrgTrend({ d, metric, setMetric }: { d: AnalyticsOverview; metric: SeriesMetric; setMetric: (m: SeriesMetric) => void }) {
  const metrics = SERIES_METRICS.filter((m) => !m.tracking || d.trackingAvailable);
  const def = metricDef(metric);
  return (
    <Card>
      <CardHeader
        title="Organization trend"
        description={`${def.label} per ${d.range.bucket}${d.teamId ? " · filtered team" : ""}`}
        actions={<Segmented label="Trend metric" value={metric} onChange={setMetric} options={metrics.map((m) => ({ value: m.key, label: m.label }))} />}
      />
      <CardBody>
        <LineChart
          buckets={d.series}
          series={[{ key: metric, name: def.label, color: "var(--s1)", values: d.series.map((b) => b[metric]) }]}
          format={def.format}
          ariaLabel={`${def.label} per ${d.range.bucket} from ${d.range.from} to ${d.range.to}`}
          emptyHint={`No ${def.label.toLowerCase()} in this range.`}
        />
      </CardBody>
    </Card>
  );
}

/* ------------------------------------------------------------------ compare */

function CompareCard({
  rows, ids, buckets, metric, setMetric, onRemove, onClear,
}: {
  rows: EmployeeRow[];
  ids: string[];
  buckets: { start: string; end: string }[];
  metric: CompareMetric;
  setMetric: (m: CompareMetric) => void;
  onRemove: (id: string) => void;
  onClear: () => void;
}) {
  // Colour follows the person (selection order), never their rank in the table.
  const picked = ids.map((id, i) => ({ row: rows.find((r) => r.id === id), color: SERIES_COLORS[i] })).filter((p): p is { row: EmployeeRow; color: string } => !!p.row);
  const def = metricDef(metric);
  return (
    <Card>
      <CardHeader
        title="Compare"
        description={picked.length < 2 ? "Tick another person in the table to compare (up to four)." : `${def.label} per bucket`}
        actions={
          <>
            <Segmented label="Compare metric" value={metric} onChange={setMetric} options={COMPARE_METRICS} />
            <Button size="sm" variant="ghost" onClick={onClear}>Clear</Button>
          </>
        }
      />
      <CardBody className="space-y-3">
        <div className="flex flex-wrap gap-2">
          {picked.map(({ row, color }) => (
            <span key={row.id} className="inline-flex items-center gap-1.5 rounded-full border border-slate-200 py-0.5 pl-2 pr-1 text-xs dark:border-slate-700">
              <span className="inline-block h-2 w-2 rounded-full" style={{ background: color }} />
              {row.name}
              <button aria-label={`Remove ${row.name} from comparison`} onClick={() => onRemove(row.id)} className="rounded-full p-0.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700 dark:hover:bg-slate-800">
                <X className="h-3 w-3" />
              </button>
            </span>
          ))}
          {picked.length < ids.length && <span className="text-xs text-slate-500">Some selected people are outside the current filter.</span>}
        </div>
        <LineChart
          buckets={buckets}
          series={picked.map(({ row, color }) => ({ key: row.id, name: row.name, color, values: rowSeries(row, metric) }))}
          format={def.format}
          ariaLabel={`${def.label} compared for ${picked.map((p) => p.row.name).join(", ")}`}
        />
      </CardBody>
    </Card>
  );
}

/* ------------------------------------------------------------------ leaderboard */

function Leaderboard({
  d, q, setQ, sort, setSort, compare, toggleCompare, onOpen,
}: {
  d: AnalyticsOverview;
  q: string;
  setQ: (v: string) => void;
  sort: { key: SortKey; dir: "asc" | "desc" };
  setSort: (s: { key: SortKey; dir: "asc" | "desc" }) => void;
  compare: string[];
  toggleCompare: (id: string) => void;
  onOpen: (id: string) => void;
}) {
  const columns = COLUMNS.filter((c) => !c.tracking || d.trackingAvailable);
  const rows = useMemo(() => {
    const needle = q.trim().toLowerCase();
    const filtered = needle ? d.employees.filter((r) => [r.name, r.title, r.team ?? "", r.employeeCode].some((f) => f.toLowerCase().includes(needle))) : d.employees;
    return sortRows(filtered, sort.key, sort.dir);
  }, [d.employees, q, sort]);

  const header = (key: SortKey, label: string, title?: string, right = true) => {
    const active = sort.key === key;
    const Icon = !active ? ChevronsUpDown : sort.dir === "asc" ? ArrowUp : ArrowDown;
    return (
      <TH key={key} className={cn(right && "text-right")}>
        <button
          type="button"
          title={title}
          onClick={() => setSort({ key, dir: active ? (sort.dir === "asc" ? "desc" : "asc") : key === "name" ? "asc" : "desc" })}
          className={cn("inline-flex items-center gap-1 uppercase tracking-wide hover:text-slate-900 dark:hover:text-white", active && "text-slate-900 dark:text-white")}
        >
          {label}
          <Icon className="h-3 w-3" aria-hidden />
          {active && <span className="sr-only">{sort.dir === "asc" ? "(sorted ascending)" : "(sorted descending)"}</span>}
        </button>
      </TH>
    );
  };

  return (
    <Card>
      <CardHeader
        title="Employees"
        description={`${rows.length} of ${d.employees.length} · click a row for details · tick to compare`}
        actions={
          <div className="relative w-full sm:w-64">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 h-4 w-4 text-slate-400" aria-hidden />
            <Input aria-label="Search employees" placeholder="Search name, title, team…" value={q} onChange={(e) => setQ(e.target.value)} className="pl-8" />
          </div>
        }
      />
      {rows.length === 0 ? (
        <EmptyState title={d.employees.length ? "No one matches your search" : "No employees in this view"} description={d.employees.length ? "Try a different name or clear the search." : "Choose another team or date range."} />
      ) : (
        <Table>
          <THead>
            <tr>
              <TH className="w-10"><GitCompareArrows className="h-3.5 w-3.5" aria-label="Compare" /></TH>
              {header("name", "Employee", undefined, false)}
              {columns.map((c) => header(c.key, c.label, c.title))}
              <TH>Trend</TH>
            </tr>
          </THead>
          <TBody>
            {rows.map((r) => {
              const picked = compare.indexOf(r.id);
              return (
                <TR key={r.id} onClick={() => onOpen(r.id)}>
                  <TD className="w-10">
                    <input
                      type="checkbox"
                      aria-label={`Compare ${r.name}`}
                      checked={picked >= 0}
                      disabled={picked < 0 && compare.length >= 4}
                      onClick={(e) => e.stopPropagation()}
                      onChange={() => toggleCompare(r.id)}
                      className="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500 dark:border-slate-600 dark:bg-slate-800"
                      style={picked >= 0 ? { accentColor: SERIES_COLORS[picked] } : undefined}
                    />
                  </TD>
                  <TD>
                    <button
                      type="button"
                      onClick={(e) => {
                        e.stopPropagation();
                        onOpen(r.id);
                      }}
                      className="flex min-w-[180px] items-center gap-2.5 text-left"
                    >
                      <Avatar name={r.name} color={r.avatarColor} size={30} />
                      <span className="min-w-0">
                        <span className="block truncate font-medium text-slate-900 hover:text-brand-600 dark:text-slate-100">{r.name}</span>
                        <span className="block truncate text-xs text-slate-500">{[r.title, r.team].filter(Boolean).join(" · ")}</span>
                      </span>
                      {r.status !== "ACTIVE" && <Badge tone="amber">{r.status.toLowerCase()}</Badge>}
                    </button>
                  </TD>
                  {columns.map((c) => (
                    <TD
                      key={c.key}
                      className={cn(
                        "whitespace-nowrap text-right tabular-nums",
                        c.key === "tasksOverdue" && r.tasksOverdue > 0 && "font-medium text-red-700 dark:text-red-400",
                        c.key === "points" && "font-medium text-slate-900 dark:text-slate-100",
                      )}
                      title={c.key === "loggedHours" ? `${fmtHours(r.approvedLogHours)} approved` : c.key === "score" && r.scoreStatus ? r.scoreStatus.toLowerCase() : undefined}
                    >
                      {c.render(r)}
                    </TD>
                  ))}
                  <TD>
                    <SparkCell values={r.trend} label={`${r.name}: accepted points per ${d.range.bucket}`} />
                  </TD>
                </TR>
              );
            })}
          </TBody>
        </Table>
      )}
    </Card>
  );
}

function SparkCell({ values, label }: { values: number[]; label: string }) {
  if (!values.some((v) => v > 0)) return <span className="text-xs text-slate-400">No output</span>;
  return <Sparkline values={values} label={label} />;
}
