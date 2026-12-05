"use client";

import { ArrowDownRight, ArrowUpRight, Minus } from "lucide-react";
import type { Kpi, KpiKey, SeriesMetric } from "@/lib/api/analytics";
import { Card, cn } from "@/components/ui";

/* ------------------------------------------------------------------ formatting */

const nf1 = new Intl.NumberFormat("en-GB", { maximumFractionDigits: 1 });
export const fmtNum = (v: number | null | undefined) => (v === null || v === undefined ? "—" : nf1.format(v));
export const fmtHours = (v: number | null | undefined) => (v === null || v === undefined ? "—" : `${nf1.format(v)} h`);
export const fmtPct = (v: number | null | undefined) => (v === null || v === undefined ? "—" : `${nf1.format(v)}%`);

export interface MetricDef {
  key: SeriesMetric;
  label: string;
  format: (v: number) => string;
  tracking?: boolean;
}

export const SERIES_METRICS: MetricDef[] = [
  { key: "points", label: "Points accepted", format: fmtNum },
  { key: "tasksCompleted", label: "Tasks completed", format: fmtNum },
  { key: "hoursWorked", label: "Hours worked", format: fmtHours },
  { key: "hoursLogged", label: "Hours logged", format: fmtHours },
  { key: "activeHours", label: "Active tracked hours", format: fmtHours, tracking: true },
  { key: "onTimeRate", label: "On-time rate", format: fmtPct },
  { key: "avgQuality", label: "Review quality", format: fmtNum },
];

export function metricDef(key: string | null | undefined): MetricDef {
  return SERIES_METRICS.find((m) => m.key === key) ?? SERIES_METRICS[0];
}

/* ------------------------------------------------------------------ KPI cards */

interface KpiDef {
  key: KpiKey;
  label: string;
  format: (v: number | null) => string;
  /** Rates compare in percentage points, counts and hours in percent. */
  points?: boolean;
  /** False for metrics where an increase is worse (late days, overdue work). */
  higherIsBetter?: boolean;
  hint?: string;
}

export const KPI_DEFS: KpiDef[] = [
  { key: "pointsAccepted", label: "Points accepted", format: fmtNum, hint: "Approved output (task baselines)" },
  { key: "tasksCompleted", label: "Tasks approved", format: fmtNum },
  { key: "onTimeRate", label: "On-time rate", format: fmtPct, points: true, hint: "Undated tasks are never late" },
  { key: "avgQuality", label: "Review quality", format: fmtNum, points: true, hint: "Average weighted rubric score" },
  { key: "hoursWorked", label: "Hours worked", format: fmtHours, hint: "Credited attendance" },
  { key: "hoursLogged", label: "Hours logged", format: fmtHours, hint: "Work logs, excluding rejected" },
  { key: "activeHours", label: "Active tracked", format: fmtHours, hint: "Desktop agent sessions" },
  { key: "attendanceRate", label: "Attendance", format: fmtPct, points: true, hint: "Present of scheduled days" },
  { key: "lateDays", label: "Late days", format: fmtNum, higherIsBetter: false },
  { key: "overdueTasks", label: "Overdue now", format: fmtNum, higherIsBetter: false, hint: "Open tasks past their due date" },
];

function delta(def: KpiDef, kpi: Kpi): { text: string; dir: "up" | "down" | "flat"; good: boolean | null } | null {
  if (kpi.value === null || kpi.previous === null) return null;
  const diff = kpi.value - kpi.previous;
  const dir = Math.abs(diff) < 1e-9 ? "flat" : diff > 0 ? "up" : "down";
  const better = def.higherIsBetter === false ? diff < 0 : diff > 0;
  const good = dir === "flat" ? null : better;
  if (def.points) return { text: `${diff > 0 ? "+" : ""}${nf1.format(diff)} pts`, dir, good };
  if (kpi.previous === 0) return { text: dir === "flat" ? "no change" : `${diff > 0 ? "+" : ""}${nf1.format(diff)}`, dir, good };
  return { text: `${diff > 0 ? "+" : ""}${nf1.format((diff / Math.abs(kpi.previous)) * 100)}%`, dir, good };
}

export function KpiGrid({ kpis, tracking, previousLabel, className }: { kpis: Partial<Record<KpiKey, Kpi>>; tracking: boolean; previousLabel: string; className?: string }) {
  const defs = KPI_DEFS.filter((d) => kpis[d.key] && (d.key !== "activeHours" || tracking));
  return (
    <div className={cn("grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5", className)}>
      {defs.map((def) => {
        const kpi = kpis[def.key]!;
        const d = delta(def, kpi);
        const Icon = d?.dir === "up" ? ArrowUpRight : d?.dir === "down" ? ArrowDownRight : Minus;
        return (
          <Card key={def.key} className="p-4">
            <p className="text-xs font-medium uppercase tracking-wide text-slate-500" title={def.hint}>{def.label}</p>
            <p className="mt-1.5 text-2xl font-semibold tabular-nums text-slate-900 dark:text-white">{def.format(kpi.value)}</p>
            <div className="mt-1 flex flex-wrap items-center gap-x-1.5 text-xs">
              {d ? (
                <>
                  <span
                    className={cn(
                      "inline-flex items-center gap-0.5 font-medium",
                      d.good === true && "text-emerald-700 dark:text-emerald-400",
                      d.good === false && "text-red-700 dark:text-red-400",
                      d.good === null && "text-slate-500",
                    )}
                  >
                    <Icon className="h-3.5 w-3.5" aria-hidden />
                    {d.text}
                  </span>
                  <span className="text-slate-500" title={`Previous period: ${def.format(kpi.previous)}`}>vs {previousLabel}</span>
                </>
              ) : (
                <span className="text-slate-500">{kpi.previous === null && kpi.value !== null ? def.hint ?? "Current state" : "No comparison"}</span>
              )}
            </div>
          </Card>
        );
      })}
    </div>
  );
}

/** Segmented control that wraps on narrow screens. */
export function Segmented<T extends string>({ value, options, onChange, label }: { value: T; options: { value: T; label: string }[]; onChange: (v: T) => void; label: string }) {
  return (
    <div role="radiogroup" aria-label={label} className="flex flex-wrap gap-1 rounded-lg bg-slate-100 p-1 dark:bg-slate-800">
      {options.map((o) => (
        <button
          key={o.value}
          type="button"
          role="radio"
          aria-checked={value === o.value}
          onClick={() => onChange(o.value)}
          className={cn(
            "rounded-md px-2.5 py-1 text-xs font-medium transition-colors",
            value === o.value ? "bg-white text-slate-900 shadow-sm dark:bg-slate-950 dark:text-white" : "text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white",
          )}
        >
          {o.label}
        </button>
      ))}
    </div>
  );
}
