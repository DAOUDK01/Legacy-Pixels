import { describe, expect, it } from "vitest";
import { buildSeed } from "./seed";
import { notifyEmployee, quietHoursEnd } from "./helpers";

const TZ = "Asia/Karachi"; // UTC+5, no DST

describe("notification preferences (section 15)", () => {
  it("skips muted ordinary kinds but always delivers mandatory notices", () => {
    const db = buildSeed();
    db.notificationPrefs = { "usr-ali": { muted: ["DUE_REMINDER", "SECURITY"], quietHours: { enabled: false, start: "20:00", end: "08:00" }, email: false } };
    const before = db.notifications.length;
    notifyEmployee(db, "emp-ali", { kind: "DUE_REMINDER", title: "Due", body: "x" });
    expect(db.notifications.length).toBe(before);
    notifyEmployee(db, "emp-ali", { kind: "SECURITY", title: "Device revoked", body: "x" });
    expect(db.notifications.length).toBe(before + 1);
    expect(db.notifications[0].mandatory).toBe(true);
  });

  it("holds ordinary notices until a cross-midnight quiet window ends", () => {
    const prefs = { muted: [], quietHours: { enabled: true, start: "20:00", end: "08:00" }, email: false };
    // 23:00 local on 1 Dec = 18:00Z -> held until 08:00 local on 2 Dec = 03:00Z
    expect(quietHoursEnd(prefs, TZ, new Date("2026-12-01T18:00:00Z"))).toBe("2026-12-02T03:00:00.000Z");
    // 06:00 local on 2 Dec = 01:00Z -> held until 08:00 local the same day
    expect(quietHoursEnd(prefs, TZ, new Date("2026-12-02T01:00:00Z"))).toBe("2026-12-02T03:00:00.000Z");
    // 12:00 local is outside the window
    expect(quietHoursEnd(prefs, TZ, new Date("2026-12-02T07:00:00Z"))).toBeUndefined();
  });
});
