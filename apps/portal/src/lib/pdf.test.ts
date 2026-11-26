import { describe, expect, it } from "vitest";
import { buildPdf } from "./pdf";

const decode = (b: Uint8Array) => Array.from(b, (c) => String.fromCharCode(c)).join("");

describe("PDF report writer (section 16)", () => {
  const table = {
    title: "Payroll register",
    meta: "Timezone Asia/Karachi | Generated 2026-11-26 | Policy v1 | FINAL",
    watermark: "Exported by Ayesha Raza (Owner)",
    columns: [{ key: "name", label: "Employee" }, { key: "net", label: "Net", align: "right" as const }],
    rows: Array.from({ length: 120 }, (_, i) => ({ name: `Employee (${i}) \\ test — x`, net: `${i}000.00` })),
  };

  it("produces a structurally valid PDF with a correct xref table", () => {
    const pdf = decode(buildPdf(table));
    expect(pdf.startsWith("%PDF-1.4")).toBe(true);
    expect(pdf.trimEnd().endsWith("%%EOF")).toBe(true);
    const startxref = Number(pdf.match(/startxref\n(\d+)/)![1]);
    expect(pdf.slice(startxref, startxref + 4)).toBe("xref");
    const offsets = [...pdf.slice(startxref).matchAll(/^(\d{10}) 00000 n $/gm)].map((m) => Number(m[1]));
    offsets.forEach((off, i) => expect(pdf.slice(off).startsWith(`${i + 1} 0 obj`)).toBe(true));
  });

  it("paginates long reports and escapes PDF special characters", () => {
    const pdf = decode(buildPdf(table));
    const pages = Number(pdf.match(/\/Count (\d+)/)![1]);
    expect(pages).toBeGreaterThan(1);
    expect(pdf).toContain(`Page ${pages} of ${pages}`);
    expect(pdf).toContain("Employee \\(0\\) \\\\ test - x");
    expect(pdf).toContain("Exported by Ayesha Raza");
  });
});
