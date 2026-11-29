import type { PolicyType } from "@/lib/types";

/**
 * Human labels and help text for policy `config` keys, per policy type. The server stores config as a
 * free-form object; this is how the portal presents and edits it. Keys not listed here fall back to a
 * plain text input labelled with the humanized key.
 */
export type PolicyFieldKind = "int" | "decimal" | "bool" | "select" | "text";

export interface PolicyField {
  key: string;
  label: string;
  help: string;
  kind: PolicyFieldKind;
  unit?: string;
  options?: { value: string; label: string }[];
  min?: number;
}

export const POLICY_FIELDS: Record<PolicyType, PolicyField[]> = {
  ATTENDANCE: [
    { key: "graceMinutes", label: "Late grace", unit: "minutes", kind: "int", min: 0, help: "For reference only: the grace that is actually applied is set on each shift template (Shifts page, edit the shift, Grace)." },
    { key: "autoCloseHours", label: "Auto-close missing check-out after", unit: "hours", kind: "int", min: 0, help: "If someone forgets to check out, the day is closed this many hours after shift end as a provisional record that needs review." },
    { key: "webCheckInAllowed", label: "Allow check-in from the web portal", kind: "bool", help: "When off, people can only check in from the desktop agent." },
    { key: "clockSkewSeconds", label: "Allowed device clock difference", unit: "seconds", kind: "int", min: 0, help: "How far a device's clock may differ from the server before its events are flagged." },
  ],
  LEAVE: [
    { key: "annualDays", label: "Annual leave", unit: "days per year", kind: "int", min: 0, help: "For reference: annual leave balances are given per person on the Leave page." },
    { key: "sickDays", label: "Sick leave", unit: "days per year", kind: "int", min: 0, help: "For reference: sick leave balances are given per person on the Leave page." },
    { key: "maxCarryoverDays", label: "Maximum carry-over", unit: "days", kind: "int", min: 0, help: "For reference: the carry-over rule written into this policy." },
    { key: "standardDayMinutes", label: "Length of a working day", unit: "minutes", kind: "int", min: 1, help: "Used to convert leave days into minutes (for example 480 = 8 hours)." },
  ],
  OVERTIME: [
    { key: "multiplier", label: "Overtime pay rate multiplier", kind: "decimal", help: "Overtime pay = normal hourly rate × this number, e.g. 1.5. An organization choice, not a statutory rate." },
    { key: "requiresPreApproval", label: "Requires pre-approval", kind: "bool", help: "For reference: overtime always goes through request, manager recommendation and payroll validation." },
    { key: "flagAfterMinutes", label: "Flag as overtime after", unit: "minutes", kind: "int", min: 0, help: "Extra time worked after shift end before it is flagged as overtime." },
    { key: "minimumBlockMinutes", label: "Smallest overtime block counted", unit: "minutes", kind: "int", min: 0, help: "Overtime shorter than this is not counted." },
  ],
  MONITORING: [
    { key: "screenshotsEnabled", label: "Take screenshots", kind: "bool", help: "Capture screenshots during active tracking sessions." },
    { key: "screenshotCadenceMinutes", label: "Screenshot every", unit: "minutes", kind: "int", min: 1, help: "How often a screenshot is taken while a tracking session is active." },
    { key: "idleThresholdMinutes", label: "Idle after", unit: "minutes", kind: "int", min: 1, help: "For reference: the idle time the agent uses is a server setting." },
    { key: "offlineAllowanceMinutes", label: "Offline allowance", unit: "minutes", kind: "int", min: 0, help: "For reference: the offline allowance the agent uses is a server setting." },
    { key: "leaseMinutes", label: "Agent check-in interval", unit: "minutes", kind: "int", min: 1, help: "For reference: the renewal interval the agent uses is a server setting." },
    { key: "domainOnly", label: "Store website domains only", kind: "bool", help: "For reference: the agent always stores website domains only (example.com), never full URLs." },
  ],
  SCORING: [
    { key: "disputeWindowDays", label: "Dispute window", unit: "days", kind: "int", min: 0, help: "How long employees have to dispute a published score." },
  ],
  RETENTION: [
    { key: "screenshotsDays", label: "Keep screenshots for", unit: "days", kind: "int", min: 1, help: "Screenshots are deleted after this many days unless on hold." },
    { key: "rawEventsDays", label: "Keep raw activity events for", unit: "days", kind: "int", min: 1, help: "Detailed activity events are deleted after this many days; summaries are kept." },
    { key: "exportsHours", label: "Keep temporary exports for", unit: "hours", kind: "int", min: 1, help: "Downloaded report files are removed after this many hours." },
  ],
  COMPENSATION: [
    {
      key: "proration", label: "Proration method", kind: "select", help: "How a monthly salary is split when someone joins or leaves mid-period.",
      options: [
        { value: "CALENDAR_DAY", label: "Calendar days in the period" },
        { value: "SCHEDULED_PAID_MINUTE", label: "Scheduled paid minutes" },
      ],
    },
    {
      key: "rounding", label: "Rounding", kind: "select", help: "For reference: payroll always rounds half-up to the smallest currency unit.",
      options: [
        { value: "HALF_UP", label: "Half up (0.5 rounds up)" },
      ],
    },
    { key: "currency", label: "Currency", kind: "text", help: "For reference: the payroll currency comes from the organization settings." },
  ],
};

export type ConfigValue = string | number | boolean;

export function humanizeKey(key: string): string {
  const s = key.replace(/([a-z0-9])([A-Z])/g, "$1 $2").replace(/[_-]+/g, " ").toLowerCase();
  return s.charAt(0).toUpperCase() + s.slice(1);
}

/** Known fields for the type first (in order), then any unknown keys present in the config. */
export function policyFields(type: PolicyType, config: Record<string, unknown> = {}): PolicyField[] {
  const known = POLICY_FIELDS[type] ?? [];
  const extra = Object.keys(config)
    .filter((k) => !known.some((f) => f.key === k))
    .map<PolicyField>((k) => ({ key: k, label: humanizeKey(k), help: "", kind: typeof config[k] === "boolean" ? "bool" : "text" }));
  return [...known, ...extra];
}

/** Display a stored value with its unit / option label. */
export function formatPolicyValue(field: PolicyField, value: unknown): string {
  if (value === undefined || value === null || value === "") return "Not set";
  if (field.kind === "bool") return value === true || value === "true" ? "Yes" : "No";
  if (field.kind === "select") return field.options?.find((o) => o.value === value)?.label ?? String(value);
  if (field.kind === "decimal" && field.key === "multiplier") return `× ${value}`;
  return field.unit ? `${value} ${field.unit}` : String(value);
}

/** Editor state is all strings; "" means "not set" and the key is left out. */
export function toFormValues(type: PolicyType, config: Record<string, unknown> = {}): Record<string, string> {
  return Object.fromEntries(policyFields(type, config).map((f) => [f.key, config[f.key] === undefined || config[f.key] === null ? "" : String(config[f.key])]));
}

/**
 * Convert editor strings back to typed config. Decimals keep the original representation (the seed
 * stores the multiplier as a string to avoid float drift); integers become numbers; booleans booleans.
 * Returns field errors for invalid numbers.
 */
export function fromFormValues(type: PolicyType, values: Record<string, string>, original: Record<string, unknown> = {}): { config: Record<string, ConfigValue>; errors: Record<string, string> } {
  const config: Record<string, ConfigValue> = {};
  const errors: Record<string, string> = {};
  for (const f of policyFields(type, original)) {
    const raw = (values[f.key] ?? "").trim();
    if (raw === "") continue;
    if (f.kind === "bool") config[f.key] = raw === "true";
    else if (f.kind === "int") {
      if (!/^-?\d+$/.test(raw)) errors[f.key] = "Enter a whole number.";
      else if (f.min !== undefined && Number(raw) < f.min) errors[f.key] = `Must be at least ${f.min}.`;
      else config[f.key] = Number(raw);
    } else if (f.kind === "decimal") {
      if (!/^\d+(\.\d+)?$/.test(raw)) errors[f.key] = "Enter a number such as 1.5.";
      else config[f.key] = typeof original[f.key] === "number" ? Number(raw) : raw;
    } else if (f.kind === "text" && typeof original[f.key] === "number" && /^-?\d+(\.\d+)?$/.test(raw)) config[f.key] = Number(raw);
    else config[f.key] = f.key === "currency" ? raw.toUpperCase() : raw;
  }
  return { config, errors };
}
