"use client";

import { useEffect, useRef, useState } from "react";
import Link from "next/link";
import { ExternalLink, X } from "lucide-react";
import { useApiQuery } from "@/lib/api/hooks";
import type { EmployeeAnalytics, SeriesMetric } from "@/lib/api/analytics";
import { fmtDate, fmtMinutes } from "@/lib/time";
import { Avatar, Badge, Card, CardBody, CardHeader, EmptyState, QueryState, Table, TBody, TD, TH, THead, TR, cn } from "@/components/ui";
import { StateBadge } from "@/components/domain";
import { BarList, HeatCalendar, LineChart, VIZ_VARS } from "./charts";
import { KpiGrid, SERIES_METRICS, Segmented, fmtNum, metricDef } from "./kpis";

/** Slide-over drill-down for one employee; Escape or the backdrop closes it. */
export function EmployeePanel({ id, from, to, onClose, previousLabel }: { id: string; from: string; to: string; onClose: () => void; previousLabel: string }) {
  const q = useApiQuery<EmployeeAnalytics>(`/analytics/employees/${id}`, { from, to }, { placeholderData: (prev) => (prev?.employee.id === id ? prev : undefined) });
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const prev = document.activeElement as HTMLElement | null;
    ref.current?.focus();
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && onClose();
    document.addEventListener("keydown", onKey);
    document.body.style.overflow = "hidden";
    return () => {
      document.removeEventListener("keydown", onKey);
      document.body.style.overflow = "";
      prev?.focus?.();
    };
  }, [onClose]);

  const name = q.data?.employee.name ?? "Employee";
  return (
    <div className="fixed inset-0 z-50 flex justify-end bg-slate-950/40 backdrop-blur-[1px]" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div
        ref={ref}
        role="dialog"
        aria-modal="true"
        aria-label={`${name} performance`}
        tabIndex={-1}
        className={cn("flex h-full w-full max-w-4xl flex-col bg-slate-50 shadow-2xl outline-none dark:bg-slate-950", VIZ_VARS)}
      >
        <div className="flex items-center gap-3 border-b border-slate-200 bg-white px-4 py-3 dark:border-slate-800 dark:bg-slate-900 sm:px-6">
          {q.data ? <Avatar name={q.data.employee.name} color={q.data.employee.avatarColor} size={40} /> : <span className="h-10 w-10 rounded-full bg-slate-200 dark:bg-slate-800" />}
          <div className="min-w-0 flex-1">
            <h2 className="truncate text-base font-semibold text-slate-900 dark:text-white">{name}</h2>
            <p className="truncate text-xs text-slate-500">
              {[q.data?.employee.title, q.data?.employee.team, q.data?.employee.employeeCode].filter(Boolean).join(" · ")}
              {q.data && q.data.employee.status !== "ACTIVE" && <Badge tone="amber" className="ml-2">{q.data.employee.status.toLowerCase()}</Badge>}
            </p>
          </div>
          <Link href={`/people/${id}`} className="hidden items-center gap-1 text-xs font-medium text-brand-600 hover:underline sm:inline-flex">
            Profile <ExternalLink className="h-3.5 w-3.5" />
          </Link>
          <button aria-label="Close" onClick={onClose} className="rounded p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700 dark:hover:bg-slate-800">
            <X className="h-5 w-5" />
          </button>
        </div>
        <div className="flex-1 overflow-y-auto px-4 py-5 sm:px-6">
          <QueryState query={q} rows={8}>{(d) => <Detail d={d} previousLabel={previousLabel} />}</QueryState>
        </div>
      </div>
    </div>
  );
}

function Detail({ d, previousLabel }: { d: EmployeeAnalytics; previousLabel: string }) {
  const [metric, setMetric] = useState<SeriesMetric>("points");
  const def = metricDef(metric);
  const metrics = SERIES_METRICS.filter((m) => !m.tracking || d.trackingAvailable);

  return (
    <div className="space-y-5">
      <KpiGrid kpis={d.kpis} tracking={d.trackingAvailable} previousLabel={previousLabel} className="xl:grid-cols-4" />

      <Card>
        <CardHeader
          title="Trend"
          description={`${def.label} per ${d.range.bucket}`}
          actions={<Segmented label="Metric" value={metric} onChange={setMetric} options={metrics.map((m) => ({ value: m.key, label: m.label }))} />}
        />
        <CardBody>
          <LineChart
            buckets={d.series}
            series={[{ key: metric, name: def.label, color: "var(--s1)", values: d.series.map((b) => b[metric]) }]}
            format={def.format}
            ariaLabel={`${def.label} for ${d.employee.name} per ${d.range.bucket}`}
            emptyHint={`No ${def.label.toLowerCase()} in this range.`}
          />
        </CardBody>
      </Card>

      <div className="grid gap-5 lg:grid-cols-2">
        <Card>
          <CardHeader title="Attendance" description="Credited presence per day (organization timezone)" />
          <CardBody>
            {d.attendance.length ? (
              <HeatCalendar from={d.range.from} to={d.range.to} days={d.attendance} fmtMinutes={(m) => fmtMinutes(m)} />
            ) : (
              <EmptyState title="No attendance records" description="No daily attendance was recorded in this range." />
            )}
          </CardBody>
        </Card>

        <Card>
          <CardHeader
            title="Score breakdown"
            description={d.score ? `Latest snapshot ${fmtDate(d.score.periodStart)} – ${fmtDate(d.score.periodEnd)} · coverage ${Math.round(d.score.coverage * 100)}%` : "From productivity score snapshots"}
            actions={d.score && <Badge tone={d.score.status === "FINAL" ? "green" : d.score.status === "DISPUTED" ? "amber" : "slate"}>{d.score.status.toLowerCase()}</Badge>}
          />
          <CardBody>
            {d.score ? (
              <>
                <p className="mb-4 text-3xl font-semibold tabular-nums text-slate-900 dark:text-white">
                  {fmtNum(d.score.score)}
                  <span className="ml-1 text-sm font-normal text-slate-500">/ 100</span>
                </p>
                <BarList
                  items={d.score.components.map((c) => ({ key: c.key, label: `${c.key} · ${c.label}`, hint: c.weight !== null ? `weight ${Math.round(c.weight * 100)}%` : undefined, value: c.value }))}
                  format={fmtNum}
                />
              </>
            ) : (
              <EmptyState title="No score snapshot" description="Scores appear once a period has scheduled time, committed output or work logs." />
            )}
          </CardBody>
        </Card>
      </div>

      <Card>
        <CardHeader title="Review quality" description="Each review decision on this person's submissions, newest first" />
        <CardBody>
          {d.reviews.length ? (
            <BarList
              items={d.reviews.map((r) => ({
                key: r.id,
                label: (
                  <>
                    {r.task} <span className="text-slate-400">#{r.submission}</span>
                  </>
                ),
                hint: `${fmtDate(r.decidedAt)} · ${r.decision === "APPROVE" ? "approved" : "revision requested"} by ${r.reviewer}`,
                value: r.quality,
                color: r.decision === "APPROVE" ? "var(--s1)" : "var(--s2)",
              }))}
              format={fmtNum}
            />
          ) : (
            <EmptyState title="No reviews in this range" />
          )}
        </CardBody>
      </Card>

      <Card>
        <CardHeader title="Tasks" description="Open now, due in this range, or approved in this range" />
        {d.tasks.length ? (
          <Table>
            <THead>
              <tr>
                <TH>Task</TH>
                <TH>State</TH>
                <TH>Due</TH>
                <TH className="text-right">Points</TH>
                <TH>On time</TH>
                <TH className="text-right">Quality</TH>
              </tr>
            </THead>
            <TBody>
              {d.tasks.map((t) => (
                <TR key={t.id}>
                  <TD>
                    <Link href={`/tasks/${t.id}`} className="font-medium text-slate-900 hover:text-brand-600 hover:underline dark:text-slate-100">{t.title}</Link>
                    <p className="text-xs text-slate-500">{t.project}</p>
                  </TD>
                  <TD><StateBadge state={t.state} /></TD>
                  <TD className={cn("whitespace-nowrap", t.overdue && "font-medium text-red-700 dark:text-red-400")}>
                    {t.dueAt ? fmtDate(t.dueAt) : <span className="text-slate-400">No due date</span>}
                    {t.overdue && <span className="block text-xs">Overdue</span>}
                  </TD>
                  <TD className="text-right tabular-nums">{fmtNum(t.points)}</TD>
                  <TD>
                    {t.onTime === null ? (
                      <span className="text-slate-400">{t.approvedAt ? "No due date" : "—"}</span>
                    ) : t.onTime ? (
                      <Badge tone="green">On time</Badge>
                    ) : (
                      <Badge tone="red">Late</Badge>
                    )}
                  </TD>
                  <TD className="text-right tabular-nums">{fmtNum(t.quality)}</TD>
                </TR>
              ))}
            </TBody>
          </Table>
        ) : (
          <EmptyState title="No tasks in this range" />
        )}
      </Card>
    </div>
  );
}
