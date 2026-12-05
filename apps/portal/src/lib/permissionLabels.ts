/**
 * Human-readable names for "action.resource:scope" permission strings, grouped by area, so the owner
 * can grant capabilities without reading raw keys.
 */

const ACTION_LABELS: Record<string, string> = {
  "dashboard.owner": "See the owner dashboard",
  "dashboard.manager": "See the manager dashboard",
  "project.read": "View projects",
  "project.manage": "Manage projects",
  "task.read": "View tasks",
  "task.manage": "Manage tasks",
  "task.work": "Work on assigned tasks",
  "submission.read": "View submissions",
  "submission.create": "Submit work",
  "submission.review": "Review submissions",
  "worklog.review": "Review work logs",
  "employee.read": "View employees",
  "employee.private.read": "View private HR records",
  "employee.manage": "Manage employees",
  "user.invite": "Invite / add people",
  "user.deactivate": "Deactivate accounts",
  "role.assign": "Assign roles",
  "team.manage": "Manage teams",
  "asset.read": "View assets",
  "asset.manage": "Manage assets",
  "attendance.read": "View attendance",
  "attendance.approve": "Approve attendance corrections",
  "attendance.recommend": "Recommend attendance corrections",
  "attendance.event": "Check in and out",
  "attendance.correct": "Request attendance corrections",
  "shift.manage": "Manage shifts and holidays",
  "leave.read": "View leave",
  "leave.approve": "Approve leave",
  "leave.recommend": "Recommend leave",
  "leave.request": "Request leave",
  "overtime.read": "View overtime",
  "overtime.recommend": "Recommend overtime",
  "overtime.validate": "Validate overtime for payroll",
  "overtime.request": "Request overtime",
  "monitoring.summary.read": "View activity summaries",
  "monitoring.evidence.read": "View screenshots (evidence)",
  "monitoring.restrict": "Restrict monitoring evidence",
  "device.read": "View devices and agents",
  "device.revoke": "Revoke devices",
  "score.read": "View productivity scores",
  "score.override": "Override scores",
  "score.dispute": "Dispute own score",
  "score.dispute.resolve": "Resolve score disputes",
  "payroll.read": "View payroll",
  "payroll.prepare": "Prepare payroll",
  "payroll.approve": "Approve payroll",
  "payroll.reopen": "Reopen payroll",
  "payroll.export": "Export payroll",
  "payslip.read": "View payslips",
  "compensation.read": "View salaries and compensation",
  "policy.read": "View policies",
  "policy.draft": "Draft policy versions",
  "policy.approve": "Approve policies",
  "admin.settings": "Change organization settings",
  "media.health.read": "View storage health",
  "audit.read": "View the audit log",
  "report.read": "View reports",
  "analytics.read": "View analytics",
};

const AREAS: { area: string; prefixes: string[] }[] = [
  { area: "Projects & work", prefixes: ["project", "task", "submission", "worklog"] },
  { area: "People & access", prefixes: ["employee", "user", "role", "team", "asset"] },
  { area: "Time & attendance", prefixes: ["attendance", "shift", "leave", "overtime"] },
  { area: "Monitoring & devices", prefixes: ["monitoring", "device"] },
  { area: "Performance", prefixes: ["score", "analytics"] },
  { area: "Payroll & pay", prefixes: ["payroll", "payslip", "compensation"] },
  { area: "Administration", prefixes: ["policy", "admin", "media", "audit", "report", "dashboard"] },
];

export const SCOPE_LABELS: Record<string, string> = {
  organization: "Whole organization",
  team: "Their team",
  project: "Their projects",
  self: "Own records",
};

export function splitPermission(p: string): { action: string; scope: string } {
  const [action, scope = "organization"] = p.split(":");
  return { action, scope };
}

function humanizeAction(action: string): string {
  const parts = action.split(".");
  const verb = parts.pop() ?? "";
  const thing = parts.join(" ");
  const s = `${verb} ${thing}`.trim();
  return s.charAt(0).toUpperCase() + s.slice(1);
}

export function permissionLabel(p: string): string {
  const { action } = splitPermission(p);
  return ACTION_LABELS[action] ?? humanizeAction(action);
}

export function scopeLabel(p: string): string {
  const { scope } = splitPermission(p);
  return SCOPE_LABELS[scope] ?? scope;
}

export function permissionArea(p: string): string {
  const prefix = splitPermission(p).action.split(".")[0];
  return AREAS.find((a) => a.prefixes.includes(prefix))?.area ?? "Other";
}

/** Group permissions by area in a stable order; within an area, sort by label then scope breadth. */
export function groupPermissions(perms: string[]): { area: string; items: string[] }[] {
  const order = [...AREAS.map((a) => a.area), "Other"];
  const scopeRank = ["organization", "team", "project", "self"];
  const groups = new Map<string, string[]>();
  for (const p of Array.from(new Set(perms))) {
    const area = permissionArea(p);
    groups.set(area, [...(groups.get(area) ?? []), p]);
  }
  return order
    .filter((a) => groups.has(a))
    .map((area) => ({
      area,
      items: groups.get(area)!.sort((a, b) => permissionLabel(a).localeCompare(permissionLabel(b)) || scopeRank.indexOf(splitPermission(a).scope) - scopeRank.indexOf(splitPermission(b).scope)),
    }));
}
