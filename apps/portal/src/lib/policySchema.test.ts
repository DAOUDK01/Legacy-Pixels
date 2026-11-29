import { describe, expect, it } from "vitest";
import { formatPolicyValue, fromFormValues, policyFields, toFormValues } from "./policySchema";
import { groupPermissions, permissionLabel, scopeLabel } from "./permissionLabels";

describe("policy settings form", () => {
  it("labels known keys and keeps unknown keys editable", () => {
    const fields = policyFields("ATTENDANCE", { graceMinutes: 10, legacyFlag: "x" });
    expect(fields.find((f) => f.key === "graceMinutes")?.label).toBe("Late grace");
    expect(fields.find((f) => f.key === "legacyFlag")?.label).toBe("Legacy flag");
  });

  it("round-trips typed values and keeps the decimal multiplier as a string", () => {
    const original = { multiplier: "1.5", requiresPreApproval: true };
    const values = toFormValues("OVERTIME", original);
    expect(values.flagAfterMinutes).toBe("");
    const { config, errors } = fromFormValues("OVERTIME", { ...values, multiplier: "2", flagAfterMinutes: "30" }, original);
    expect(errors).toEqual({});
    expect(config).toEqual({ multiplier: "2", requiresPreApproval: true, flagAfterMinutes: 30 });
  });

  it("rejects non-numeric minutes", () => {
    expect(fromFormValues("ATTENDANCE", { graceMinutes: "ten" }).errors.graceMinutes).toBeTruthy();
  });

  it("formats values for display", () => {
    const f = policyFields("ATTENDANCE").find((x) => x.key === "webCheckInAllowed")!;
    expect(formatPolicyValue(f, true)).toBe("Yes");
    expect(formatPolicyValue(policyFields("ATTENDANCE")[0], 10)).toBe("10 minutes");
  });
});

describe("permission labels", () => {
  it("names permissions in plain words with a scope", () => {
    expect(permissionLabel("employee.manage:organization")).toBe("Manage employees");
    expect(scopeLabel("task.read:team")).toBe("Their team");
    expect(groupPermissions(["payroll.read:organization", "employee.manage:organization"]).map((g) => g.area)).toEqual(["People & access", "Payroll & pay"]);
  });
});
