import { cn } from "@/components/ui/cn";

const SIZES = {
  sm: { word: "text-base tracking-[0.18em]", tag: "text-[7px] tracking-[0.28em]", gap: "mt-0.5" },
  md: { word: "text-xl tracking-[0.2em]", tag: "text-[8px] tracking-[0.3em]", gap: "mt-1" },
  lg: { word: "text-3xl tracking-[0.22em]", tag: "text-[10px] tracking-[0.34em]", gap: "mt-1.5" },
} as const;

/**
 * The Legacy Pixels text wordmark, as used on the company site: "LEGACY" in the current text colour and
 * "PIXELS" in brand red (#e50914), bold, uppercase and widely spaced, with the optional tagline
 * "TURNING NAMES INTO LEGENDS" in tiny grey caps. "LEGACY" inherits `color`, so it works on light, dark
 * and coloured backgrounds (pass a text colour via `className`).
 */
export function BrandWordmark({
  size = "md", tagline = false, className, taglineClassName,
}: {
  size?: keyof typeof SIZES;
  tagline?: boolean;
  className?: string;
  taglineClassName?: string;
}) {
  const s = SIZES[size];
  return (
    <span className={cn("inline-flex flex-col leading-none", className)}>
      <span className={cn("whitespace-nowrap font-extrabold uppercase", s.word)} aria-label="Legacy Pixels">
        <span aria-hidden>LEGACY</span>
        <span aria-hidden className="text-[#e50914]">PIXELS</span>
      </span>
      {tagline && (
        <span className={cn("whitespace-nowrap font-medium uppercase text-slate-500 dark:text-slate-400", s.tag, s.gap, taglineClassName)}>
          Turning names into legends
        </span>
      )}
    </span>
  );
}
