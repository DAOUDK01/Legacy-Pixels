"use client";

/**
 * Hand-written SVG charts for the analytics section (no chart dependency, keeps the static export small).
 * Colours come from CSS custom properties set by VIZ_VARS, with separately chosen light and dark steps
 * of the validated reference palette (categorical slots 1-4, status colours reserved for state).
 */
import { useEffect, useId, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from "react";
import { cn } from "@/components/ui";

/** Put on a wrapper element: series and status colours for light and dark mode. */
export const VIZ_VARS = cn(
  "[--s1:#257de0] [--s2:#f47230] [--s3:#00b894] [--s4:#f2a600]",
  "dark:[--s1:#338ced] dark:[--s2:#e76624] dark:[--s3:#00a888] dark:[--s4:#d28e05]",
  "[--good:#0b8a3e] [--warn:#c98500] [--bad:#d63b3b] dark:[--good:#2fbf62] dark:[--warn:#e0a21a] dark:[--bad:#f06565]",
  "[--seq1:#cce3fd] [--seq2:#84b9f3] [--seq3:#338ced] [--seq4:#1b64be] dark:[--seq1:#0e3d7e] dark:[--seq2:#1757ac] dark:[--seq3:#257de0] dark:[--seq4:#6aabf1]",
);

export const SERIES_COLORS = ["var(--s1)", "var(--s2)", "var(--s3)", "var(--s4)"];

export interface LineSeries {
  key: string;
  name: string;
  color: string;
  values: (number | null)[];
}

/* ------------------------------------------------------------------ helpers */

function useWidth<T extends HTMLElement>(fallback = 640) {
  const ref = useRef<T>(null);
  const [width, setWidth] = useState(fallback);
  useEffect(() => {
    const el = ref.current;
    if (!el || typeof ResizeObserver === "undefined") return;
    const ro = new ResizeObserver(([entry]) => setWidth(Math.max(240, Math.floor(entry.contentRect.width))));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  return [ref, width] as const;
}

/** A rounded axis maximum and 4 evenly spaced ticks. */
function niceScale(max: number): { max: number; ticks: number[] } {
  if (!(max > 0)) return { max: 1, ticks: [0, 0.25, 0.5, 0.75, 1].map((t) => t * 1) };
  const raw = max / 4;
  const mag = 10 ** Math.floor(Math.log10(raw));
  const step = [1, 2, 2.5, 5, 10].map((m) => m * mag).find((s) => s >= raw) ?? raw;
  const top = step * 4;
  return { max: top, ticks: [0, 1, 2, 3, 4].map((i) => i * step) };
}

const shortDate = (iso: string) => new Date(`${iso}T12:00:00Z`).toLocaleDateString("en-GB", { day: "numeric", month: "short", timeZone: "UTC" });

export function bucketLabel(b: { start: string; end: string }): string {
  return b.start === b.end ? shortDate(b.start) : `${shortDate(b.start)} – ${shortDate(b.end)}`;
}

/* ------------------------------------------------------------------ line chart */

/**
 * One-axis line chart with a crosshair tooltip (pointer and keyboard). Null values break the line.
 * Two or more series get a legend; up to four are also direct-labelled at their last point.
 */
export function LineChart({
  buckets, series, format, height = 240, ariaLabel, emptyHint,
}: {
  buckets: { start: string; end: string }[];
  series: LineSeries[];
  format: (v: number) => string;
  height?: number;
  ariaLabel: string;
  emptyHint?: ReactNode;
}) {
  const [ref, width] = useWidth<HTMLDivElement>();
  const [hover, setHover] = useState<number | null>(null);
  const titleId = useId();
  const n = buckets.length;
  const pad = { l: 44, r: series.length > 1 ? 72 : 16, t: 12, b: 26 };
  const w = width;
  const plotW = Math.max(10, w - pad.l - pad.r);
  const plotH = height - pad.t - pad.b;
  const allValues = series.flatMap((s) => s.values.filter((v): v is number => v !== null));
  const { max, ticks } = niceScale(Math.max(0, ...allValues));
  const x = (i: number) => pad.l + (n <= 1 ? plotW / 2 : (i / (n - 1)) * plotW);
  const y = (v: number) => pad.t + plotH - (v / max) * plotH;

  const paths = useMemo(
    () =>
      series.map((s) => {
        let d = "";
        let pen = false;
        s.values.forEach((v, i) => {
          if (v === null) {
            pen = false;
            return;
          }
          d += `${pen ? "L" : "M"}${x(i).toFixed(1)},${y(v).toFixed(1)}`;
          pen = true;
        });
        return d;
      }),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [series, width, height, max, n],
  );

  const tickEvery = Math.max(1, Math.ceil(n / Math.max(2, Math.floor(plotW / 72))));
  const pick = (clientX: number, rect: DOMRect) => {
    const rel = clientX - rect.left - pad.l;
    const i = n <= 1 ? 0 : Math.round((rel / plotW) * (n - 1));
    setHover(Math.max(0, Math.min(n - 1, i)));
  };
  const onKey = (e: KeyboardEvent) => {
    if (e.key === "ArrowRight") setHover((h) => Math.min(n - 1, (h ?? -1) + 1));
    else if (e.key === "ArrowLeft") setHover((h) => Math.max(0, (h ?? n) - 1));
    else if (e.key === "Escape") setHover(null);
    else return;
    e.preventDefault();
  };

  if (allValues.length === 0) {
    return <div className="flex h-40 items-center justify-center text-sm text-slate-500">{emptyHint ?? "No data in this range."}</div>;
  }

  const tipLeft = hover !== null ? Math.min(Math.max(x(hover), 90), w - 90) : 0;
  const lastIndex = (s: LineSeries) => {
    for (let i = s.values.length - 1; i >= 0; i--) if (s.values[i] !== null) return i;
    return -1;
  };

  return (
    <div className="space-y-2">
      {series.length > 1 && (
        <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-300" aria-label="Legend">
          {series.map((s) => (
            <li key={s.key} className="flex items-center gap-1.5">
              <span className="inline-block h-0.5 w-4 rounded" style={{ background: s.color }} />
              {s.name}
            </li>
          ))}
        </ul>
      )}
      <div ref={ref} className="relative w-full select-none">
        <svg
          width={w}
          height={height}
          role="img"
          aria-labelledby={titleId}
          tabIndex={0}
          onKeyDown={onKey}
          onBlur={() => setHover(null)}
          onPointerMove={(e) => pick(e.clientX, e.currentTarget.getBoundingClientRect())}
          onPointerLeave={() => setHover(null)}
          className="block touch-pan-y rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
        >
          <title id={titleId}>{ariaLabel}</title>
          {ticks.map((t) => (
            <g key={t}>
              <line x1={pad.l} x2={pad.l + plotW} y1={y(t)} y2={y(t)} className="stroke-slate-200 dark:stroke-slate-800" strokeWidth={1} />
              <text x={pad.l - 6} y={y(t) + 3} textAnchor="end" className="fill-slate-500 text-[10px] tabular-nums">{format(t)}</text>
            </g>
          ))}
          {buckets.map((b, i) =>
            i % tickEvery === 0 ? (
              <text key={b.start} x={x(i)} y={height - 8} textAnchor="middle" className="fill-slate-500 text-[10px]">{shortDate(b.start)}</text>
            ) : null,
          )}
          {hover !== null && <line x1={x(hover)} x2={x(hover)} y1={pad.t} y2={pad.t + plotH} className="stroke-slate-400 dark:stroke-slate-500" strokeWidth={1} strokeDasharray="3 3" />}
          {series.map((s, si) => (
            <g key={s.key}>
              <path d={paths[si]} fill="none" style={{ stroke: s.color }} strokeWidth={2} strokeLinejoin="round" strokeLinecap="round" />
              {/* Isolated points (neighbours are null) would be invisible as a path. */}
              {s.values.map((v, i) =>
                v !== null && (s.values[i - 1] ?? null) === null && (s.values[i + 1] ?? null) === null ? (
                  <circle key={i} cx={x(i)} cy={y(v)} r={3} style={{ fill: s.color }} />
                ) : null,
              )}
              {hover !== null && s.values[hover] !== null && (
                <circle cx={x(hover)} cy={y(s.values[hover]!)} r={4.5} style={{ fill: s.color }} className="stroke-white dark:stroke-slate-900" strokeWidth={2} />
              )}
              {series.length > 1 && series.length <= 4 && lastIndex(s) >= 0 && (
                <text x={x(lastIndex(s)) + 6} y={y(s.values[lastIndex(s)]!) + 3} className="fill-slate-600 text-[10px] dark:fill-slate-300">
                  {s.name.split(" ")[0]}
                </text>
              )}
            </g>
          ))}
        </svg>
        {hover !== null && (
          <div
            role="status"
            className="pointer-events-none absolute top-0 z-10 min-w-[150px] -translate-x-1/2 rounded-md border border-slate-200 bg-white/95 px-3 py-2 text-xs shadow-lg dark:border-slate-700 dark:bg-slate-900/95"
            style={{ left: tipLeft }}
          >
            <p className="mb-1 font-medium text-slate-900 dark:text-slate-100">{bucketLabel(buckets[hover])}</p>
            {series.map((s) => (
              <p key={s.key} className="flex items-center justify-between gap-3 text-slate-600 dark:text-slate-300">
                <span className="flex items-center gap-1.5">
                  <span className="inline-block h-2 w-2 rounded-full" style={{ background: s.color }} />
                  {s.name}
                </span>
                <span className="font-medium tabular-nums text-slate-900 dark:text-slate-100">{s.values[hover] === null ? "—" : format(s.values[hover]!)}</span>
              </p>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}

/* ------------------------------------------------------------------ sparkline */

export function Sparkline({ values, color = "var(--s1)", width = 88, height = 24, label }: { values: (number | null)[]; color?: string; width?: number; height?: number; label: string }) {
  const nums = values.map((v) => v ?? 0);
  const max = Math.max(...nums, 0);
  if (nums.length === 0) return null;
  const x = (i: number) => (nums.length <= 1 ? width / 2 : 2 + (i / (nums.length - 1)) * (width - 4));
  const y = (v: number) => height - 3 - (max > 0 ? (v / max) * (height - 6) : 0);
  const d = nums.map((v, i) => `${i ? "L" : "M"}${x(i).toFixed(1)},${y(v).toFixed(1)}`).join("");
  const last = nums.length - 1;
  return (
    <svg width={width} height={height} role="img" aria-label={label} className="overflow-visible">
      <title>{label}</title>
      <line x1={0} x2={width} y1={height - 3} y2={height - 3} className="stroke-slate-200 dark:stroke-slate-800" strokeWidth={1} />
      <path d={d} fill="none" style={{ stroke: color }} strokeWidth={1.5} strokeLinejoin="round" strokeLinecap="round" />
      <circle cx={x(last)} cy={y(nums[last])} r={2} style={{ fill: color }} />
    </svg>
  );
}

/* ------------------------------------------------------------------ horizontal bars */

/** Labelled horizontal bars on a 0-max scale; null values render as "N/A". */
export function BarList({
  items, max = 100, format = (v) => String(v), color = "var(--s1)",
}: {
  items: { key: string; label: ReactNode; hint?: ReactNode; value: number | null; color?: string }[];
  max?: number;
  format?: (v: number) => string;
  color?: string;
}) {
  return (
    <ul className="space-y-3">
      {items.map((it) => (
        <li key={it.key}>
          <div className="mb-1 flex items-baseline justify-between gap-3 text-sm">
            <span className="min-w-0 truncate text-slate-700 dark:text-slate-300">
              {it.label}
              {it.hint && <span className="ml-2 text-xs text-slate-500">{it.hint}</span>}
            </span>
            <span className="shrink-0 font-medium tabular-nums text-slate-900 dark:text-slate-100">{it.value === null ? "N/A" : format(it.value)}</span>
          </div>
          <div className="h-2 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800" title={it.value === null ? "Not applicable" : format(it.value)}>
            {it.value !== null && (
              <div className="h-full rounded-full" style={{ width: `${Math.max(0, Math.min(100, (it.value / (max || 1)) * 100))}%`, background: it.color ?? color }} />
            )}
          </div>
        </li>
      ))}
    </ul>
  );
}

/* ------------------------------------------------------------------ attendance heat calendar */

export interface CalendarDay {
  date: string;
  status: string;
  creditedMinutes: number;
  scheduledMinutes: number;
  lateMinutes: number;
  provisional: boolean;
}

const STATUS_LABEL: Record<string, string> = {
  PRESENT: "Present", LATE: "Late", INCOMPLETE: "Incomplete", ABSENT: "Absent", UNKNOWN: "Unknown", LEAVE: "Leave", HOLIDAY: "Holiday", OFF: "Day off",
};

function cellFill(d: CalendarDay | undefined): { fill: string; pattern?: boolean } {
  if (!d) return { fill: "transparent" };
  switch (d.status) {
    case "PRESENT":
    case "INCOMPLETE": {
      const ratio = d.scheduledMinutes > 0 ? d.creditedMinutes / d.scheduledMinutes : 1;
      return { fill: ratio >= 0.95 ? "var(--seq4)" : ratio >= 0.75 ? "var(--seq3)" : ratio >= 0.4 ? "var(--seq2)" : "var(--seq1)" };
    }
    case "LATE":
      return { fill: "var(--warn)" };
    case "ABSENT":
      return d.provisional ? { fill: "var(--bad)", pattern: true } : { fill: "var(--bad)" };
    case "LEAVE":
    case "HOLIDAY":
      return { fill: "var(--s3)", pattern: true };
    default:
      return { fill: "" };
  }
}

/** Week columns (Mon-Sun rows) from `from` to `to`; hover or focus a day for its details. */
export function HeatCalendar({ from, to, days, fmtMinutes }: { from: string; to: string; days: CalendarDay[]; fmtMinutes: (m: number) => string }) {
  const byDate = useMemo(() => new Map(days.map((d) => [d.date, d])), [days]);
  const [active, setActive] = useState<string | null>(null);
  const patternId = useId().replace(/:/g, "");
  const cell = 14;
  const gap = 3;
  const start = new Date(`${from}T12:00:00Z`);
  const offset = (start.getUTCDay() + 6) % 7; // Monday first
  const total = Math.round((new Date(`${to}T12:00:00Z`).getTime() - start.getTime()) / 86400000) + 1;
  const cells = Array.from({ length: total }, (_, i) => {
    const d = new Date(start.getTime() + i * 86400000).toISOString().slice(0, 10);
    const pos = i + offset;
    return { date: d, col: Math.floor(pos / 7), row: pos % 7 };
  });
  const cols = (cells.at(-1)?.col ?? 0) + 1;
  const w = 18 + cols * (cell + gap);
  const h = 7 * (cell + gap);
  const info = active ? byDate.get(active) : undefined;
  const counts = days.reduce<Record<string, number>>((acc, d) => ((acc[d.status] = (acc[d.status] ?? 0) + 1), acc), {});

  return (
    <div className="space-y-3">
      <div className="overflow-x-auto pb-1">
        <svg width={w} height={h} role="img" aria-label={`Attendance calendar: ${Object.entries(counts).map(([s, c]) => `${c} ${(STATUS_LABEL[s] ?? s).toLowerCase()}`).join(", ") || "no attendance records"}`}>
          <defs>
            {(["s3", "bad"] as const).map((c) => (
              <pattern key={c} id={`${patternId}-${c}`} width="4" height="4" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                <rect width="4" height="4" style={{ fill: `var(--${c})` }} opacity="0.3" />
                <line x1="0" y1="0" x2="0" y2="4" style={{ stroke: `var(--${c})` }} strokeWidth="2" />
              </pattern>
            ))}
          </defs>
          {["M", "", "W", "", "F", "", ""].map((l, i) => (
            <text key={i} x={0} y={i * (cell + gap) + cell - 3} className="fill-slate-400 text-[9px]">{l}</text>
          ))}
          {cells.map((c) => {
            const d = byDate.get(c.date);
            const { fill, pattern } = cellFill(d);
            const label = d
              ? `${c.date}: ${STATUS_LABEL[d.status] ?? d.status}${d.creditedMinutes ? `, ${fmtMinutes(d.creditedMinutes)} credited` : ""}${d.lateMinutes ? `, ${d.lateMinutes}m late` : ""}${d.provisional ? " (provisional)" : ""}`
              : `${c.date}: no record`;
            return (
              <g key={c.date}>
                <rect
                  x={18 + c.col * (cell + gap)}
                  y={c.row * (cell + gap)}
                  width={cell}
                  height={cell}
                  rx={3}
                  style={pattern ? { fill: `url(#${patternId}-${fill === "var(--bad)" ? "bad" : "s3"})` } : fill ? { fill } : undefined}
                  className={cn(
                    !fill && "fill-slate-100 dark:fill-slate-800",
                    !d && "fill-transparent stroke-slate-200 dark:stroke-slate-800",
                    active === c.date && "stroke-slate-900 dark:stroke-white",
                    "cursor-default outline-none",
                  )}
                  strokeWidth={active === c.date ? 2 : 1}
                  tabIndex={d ? 0 : -1}
                  aria-label={label}
                  onPointerEnter={() => setActive(c.date)}
                  onPointerLeave={() => setActive((a) => (a === c.date ? null : a))}
                  onFocus={() => setActive(c.date)}
                  onBlur={() => setActive(null)}
                >
                  <title>{label}</title>
                </rect>
              </g>
            );
          })}
        </svg>
      </div>
      <p className="min-h-[1.25rem] text-xs text-slate-600 dark:text-slate-300" aria-live="polite">
        {info ? (
          <>
            <span className="font-medium text-slate-900 dark:text-slate-100">{shortDate(info.date)}</span> · {STATUS_LABEL[info.status] ?? info.status}
            {info.creditedMinutes > 0 && <> · {fmtMinutes(info.creditedMinutes)} credited of {fmtMinutes(info.scheduledMinutes)}</>}
            {info.lateMinutes > 0 && <> · {info.lateMinutes}m late</>}
            {info.provisional && <> · provisional</>}
          </>
        ) : (
          "Hover or focus a day for details."
        )}
      </p>
      <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-300">
        {[
          { label: "Present (darker = more of the shift credited)", fill: "var(--seq4)", count: (counts.PRESENT ?? 0) + (counts.INCOMPLETE ?? 0) },
          { label: "Late", fill: "var(--warn)", count: counts.LATE ?? 0 },
          { label: "Absent", fill: "var(--bad)", count: counts.ABSENT ?? 0 },
          { label: "Leave / holiday", fill: "var(--s3)", pattern: true, count: (counts.LEAVE ?? 0) + (counts.HOLIDAY ?? 0) },
          { label: "Day off", fill: "", count: (counts.OFF ?? 0) + (counts.UNKNOWN ?? 0) },
        ].map((l) => (
          <li key={l.label} className="flex items-center gap-1.5">
            <span
              className={cn("inline-block h-3 w-3 rounded-sm", !l.fill && "bg-slate-100 dark:bg-slate-800")}
              style={l.fill ? { background: l.pattern ? `repeating-linear-gradient(45deg, ${l.fill} 0 2px, transparent 2px 4px)` : l.fill } : undefined}
            />
            {l.label}
            <span className="tabular-nums text-slate-400">({l.count})</span>
          </li>
        ))}
      </ul>
    </div>
  );
}
