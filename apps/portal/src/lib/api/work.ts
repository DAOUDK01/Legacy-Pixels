/** Delivery domain DTOs and the chunked upload client (spec sections 7, 18, 24). */
import type * as T from "@/lib/types";
import { api, API_MODE, ApiError, BASE_URL, newIdempotencyKey, readCsrfToken } from "./transport";

export type TaskRow = T.Task & { projectCode: string; projectName: string; dependencyBlocked: boolean };
export type SubmissionView = T.Submission & { media: T.MediaAsset[]; previousMedia?: T.MediaAsset[] };

export interface TaskPermissions {
  isManager: boolean;
  isAssignee: boolean;
  isReviewer: boolean;
  canEdit: boolean;
  canSubmit: boolean;
  canReview: boolean;
  canComment: boolean;
  canLogWork: boolean;
  selfReviewBlocked: boolean;
  dependencyBlocked: boolean;
  transitions: string[];
}

export interface DepRef {
  id: string;
  title: string;
  state: T.TaskState;
  visible: boolean;
}

export interface TaskDetail {
  task: T.Task;
  project: Pick<T.Project, "id" | "code" | "name" | "state" | "managerId" | "memberIds">;
  events: T.TaskEvent[];
  comments: T.TaskComment[];
  submissions: SubmissionView[];
  reviews: T.ReviewDecision[];
  predecessors: DepRef[];
  successors: DepRef[];
  workLogs: T.WorkLog[];
  audit: T.AuditEvent[];
  permissions: TaskPermissions;
}

export interface TaskList extends T.Page<TaskRow> {
  total: number;
}

export interface ProjectActivity {
  id: string;
  at: string;
  actorId?: string;
  actorLabel?: string;
  kind: "task" | "project";
  taskId?: string;
  title: string;
  reason?: string;
}

export interface ProjectDetail {
  project: T.Project;
  tasks: TaskRow[];
  activity: ProjectActivity[];
  deliverables: { review: T.ReviewDecision; submission: SubmissionView; task: TaskRow }[];
  permissions: { canManage: boolean; canCreateTask: boolean; transitions: string[] };
}

export interface ReviewQueue {
  items: { task: TaskRow; submission?: SubmissionView; selfReview: boolean; priorDecisions: number }[];
  recent: { review: T.ReviewDecision; taskTitle: string; sequence: number }[];
  canSeeTeam: boolean;
}

export type WorkLogRow = T.WorkLog & { taskTitle: string };
export interface WorkLogList {
  items: WorkLogRow[];
  assignable: { id: string; title: string }[];
  canReview: boolean;
}

export const TASK_STATES: T.TaskState[] = ["DRAFT", "ASSIGNED", "IN_PROGRESS", "BLOCKED", "SUBMITTED", "REVISION_REQUESTED", "APPROVED", "COMPLETED", "CANCELLED"];
export const PRIORITIES: T.Priority[] = ["URGENT", "HIGH", "MEDIUM", "LOW"];
export const PROJECT_STATES: T.ProjectState[] = ["DRAFT", "ACTIVE", "ON_HOLD", "COMPLETED", "ARCHIVED", "CANCELLED"];

export const TRANSITION_LABELS: Record<string, string> = {
  assign: "Assign",
  start: "Start work",
  block: "Mark blocked",
  unblock: "Unblock",
  complete: "Close as completed",
  cancel: "Cancel task",
  reopen: "Reopen for revision",
  override_dependencies: "Override dependencies",
  activate: "Activate",
  hold: "Put on hold",
  archive: "Archive",
  unarchive: "Unarchive",
};

/* ------------------------------------------------------------------ uploads */

export interface UploadProgress {
  key: string;
  name: string;
  size: number;
  state: T.MediaState | "QUEUED";
  progress: number;
  mediaId?: string;
  error?: string;
}


async function withRetry<X>(fn: () => Promise<X>, attempts = 4): Promise<X> {
  let last: unknown;
  for (let i = 0; i < attempts; i++) {
    try {
      return await fn();
    } catch (e) {
      last = e;
      if (!(e instanceof ApiError) || !e.body.retryable || i === attempts - 1) throw e;
      // Exponential backoff with jitter (section 18).
      await new Promise((r) => setTimeout(r, 2 ** i * 400 + Math.random() * 250));
    }
  }
  throw last;
}

/**
 * Upload intent -> chunks -> complete. Chunks go to the application broker, never directly to Drive.
 * In mock mode no bytes leave the browser; chunk calls are coalesced to at most 6 progress steps.
 */
export async function uploadFile(
  file: File,
  ctx: { taskId: string; submissionDraftId: string; category?: T.MediaCategory },
  onUpdate: (p: Partial<UploadProgress>) => void,
): Promise<string> {
  const blocked = blockedExtension(file.name);
  if (blocked) throw new ApiError(400, { code: "VALIDATION_ERROR", message: blockedMessage(blocked), requestId: "client", retryable: false });
  const intent = await api.post<{ uploadId: string; mediaId: string; chunkBytes: number; expiresAt: string }>(
    "/uploads",
    { taskId: ctx.taskId, submissionDraftId: ctx.submissionDraftId, category: ctx.category ?? "PROJECT_OUTPUT", name: file.name, sizeBytes: file.size, mimeType: file.type || "application/octet-stream" },
    { idempotencyKey: newIdempotencyKey() },
  );
  onUpdate({ mediaId: intent.mediaId, state: "RECEIVING", progress: 0 });
  const step = API_MODE === "mock" ? Math.max(intent.chunkBytes, Math.ceil(file.size / 6)) : intent.chunkBytes;
  let offset = 0;
  while (offset < file.size) {
    const end = Math.min(offset + step, file.size);
    const start = offset;
    if (API_MODE === "mock") {
      await withRetry(() => api.put(`/uploads/${intent.uploadId}/chunks`, { start, end, total: file.size }));
    } else {
      await withRetry(async () => {
        const res = await fetch(`${BASE_URL}/uploads/${intent.uploadId}/chunks`, {
          method: "PUT",
          credentials: "include",
          headers: {
            "Content-Range": `bytes ${start}-${end - 1}/${file.size}`,
            "Content-Type": "application/octet-stream",
            Accept: "application/json",
            ...(readCsrfToken() ? { "X-CSRF-Token": readCsrfToken()! } : {}),
          },
          body: file.slice(start, end),
        });
        if (!res.ok) throw new ApiError(res.status, await res.json().catch(() => ({ code: "DEPENDENCY_UNAVAILABLE", message: "Upload failed", requestId: "client", retryable: true })));
      });
    }
    offset = end;
    onUpdate({ progress: offset / file.size });
  }
  const done = await api.post<{ mediaId: string; state: T.MediaState }>(`/uploads/${intent.uploadId}/complete`);
  onUpdate({ state: done.state, progress: 1 });
  return done.mediaId;
}

export const ACCEPT_HINT = "Images, PDFs, design sources, video and .zip archives up to 10 GiB. Scripts (.php, .aspx, .py, .pl...), executables and other archive types are blocked.";

/** Mirrors the API's upload rules so a blocked file is refused before any bytes are sent. */
const BLOCKED_LAST = new Set([
  "exe", "msi", "bat", "cmd", "com", "scr", "ps1", "vbs", "js", "jar", "sh", "dll", "html", "htm", "svgz", "hta", "lnk", "apk", "app", "dmg", "iso",
  "rar", "7z", "tar", "gz", "bz2", "xz", "cab",
]);
const BLOCKED_SCRIPTS = new Set([
  "php", "php3", "php4", "php5", "php7", "php8", "phtml", "pht", "phps", "phar", "inc",
  "asp", "aspx", "ascx", "ashx", "asmx", "asax", "axd", "cshtml", "vbhtml", "config", "cer", "asa",
  "jsp", "jspx", "jsw", "jsv", "jspf", "war",
  "py", "pyc", "pyo", "pyw", "pyz",
  "pl", "pm", "cgi", "fcgi", "rb", "erb", "lua", "tcl",
  "bash", "zsh", "csh", "ksh", "psm1", "psd1", "vbe", "jse", "wsf", "wsh", "reg", "scf", "pif", "cpl", "msc",
  "shtml", "shtm", "stm", "xhtml", "htaccess", "htpasswd", "mjs", "cjs",
]);

/** The refused extension in a file name ("photo.php.jpg" -> "php"), or null when the name is fine. */
export function blockedExtension(name: string): string | null {
  const parts = name.replace(/[.\s]+$/, "").toLowerCase().split(".");
  if (parts.length < 2) return null;
  const last = parts[parts.length - 1].trim();
  if (BLOCKED_LAST.has(last) || BLOCKED_SCRIPTS.has(last)) return last;
  for (const part of parts.slice(0, -1)) if (BLOCKED_SCRIPTS.has(part.trim())) return part.trim();
  return null;
}

export function blockedMessage(ext: string): string {
  return `.${ext} files are blocked (scripts such as .php, .aspx, .py and .pl, executables, web pages and unapproved archive types). Use .zip for archives.`;
}

/** True for an absolute http(s) address with a real host name, the same rule the API applies. */
export function validLink(url: string): boolean {
  const value = url.trim();
  if (!value || value.length > 2048 || /[\s\u0000-\u001f\u007f]/.test(value)) return false;
  try {
    const u = new URL(value);
    return (u.protocol === "https:" || u.protocol === "http:") && u.hostname.includes(".") && !u.username;
  } catch {
    return false;
  }
}
