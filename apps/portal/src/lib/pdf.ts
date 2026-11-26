/**
 * Minimal dependency-free PDF writer for tabular reports (section 16: PDF reports apply the same
 * authorization scope as CSV). Produces landscape A4 pages in a monospace font so columns align,
 * with a header, metadata line, identifying watermark and page numbers on every page.
 */

export interface PdfTable {
  title: string;
  subtitle?: string;
  meta: string; // timezone, generated_at, cutoff, policy version, provisional/final
  watermark: string; // who exported it and when
  columns: { key: string; label: string; align?: "left" | "right" }[];
  rows: Record<string, string | number | null | undefined>[];
  footerNotes?: string[];
}

const PAGE_W = 842; // A4 landscape, points
const PAGE_H = 595;
const MARGIN = 36;
const FONT_SIZE = 7.5;
const LINE_H = 10;
const CHAR_W = FONT_SIZE * 0.6; // Courier advance width
const MAX_CHARS = Math.floor((PAGE_W - MARGIN * 2) / CHAR_W);

/** PDF string literal escaping; non-Latin-1 characters are replaced so the standard font can show them. */
function esc(s: string): string {
  return s
    .replace(/[^\x20-\x7e\xa0-\xff]/g, (c) => (c === "—" || c === "–" ? "-" : c === "…" ? "..." : c === "’" ? "'" : "?"))
    .replace(/\\/g, "\\\\")
    .replace(/\(/g, "\\(")
    .replace(/\)/g, "\\)");
}

function fit(value: string, width: number, align: "left" | "right" = "left"): string {
  const v = value.length > width ? value.slice(0, Math.max(0, width - 1)) + "~" : value;
  return align === "right" ? v.padStart(width) : v.padEnd(width);
}

/** Column widths proportional to content, capped to the printable width. */
function layout(t: PdfTable): number[] {
  const natural = t.columns.map((c) => Math.min(40, Math.max(c.label.length, ...t.rows.map((r) => String(r[c.key] ?? "-").length))));
  const gaps = t.columns.length - 1;
  let total = natural.reduce((a, b) => a + b, 0) + gaps;
  const widths = [...natural];
  while (total > MAX_CHARS) {
    const i = widths.indexOf(Math.max(...widths));
    if (widths[i] <= 6) break;
    widths[i] -= 1;
    total -= 1;
  }
  return widths;
}

export function buildPdf(t: PdfTable): Uint8Array {
  const widths = layout(t);
  const line = (cells: string[]) => cells.join(" ");
  const header = line(t.columns.map((c, i) => fit(c.label.toUpperCase(), widths[i], c.align)));
  const rule = "-".repeat(Math.min(MAX_CHARS, header.length));
  const body = t.rows.map((r) => line(t.columns.map((c, i) => fit(r[c.key] === null || r[c.key] === undefined ? "-" : String(r[c.key]), widths[i], c.align))));
  if (body.length === 0) body.push("No rows for these filters.");

  const topY = PAGE_H - MARGIN;
  const headerBlock = 4; // title, subtitle/meta lines before the table
  const perPage = Math.floor((PAGE_H - MARGIN * 2) / LINE_H) - headerBlock - 4;
  const chunks: string[][] = [];
  for (let i = 0; i < body.length; i += perPage) chunks.push(body.slice(i, i + perPage));
  const notes = t.footerNotes ?? [];

  const pageStreams = chunks.map((rows, pi) => {
    const ops: string[] = [];
    const text = (x: number, y: number, size: number, s: string, font = "F1") => ops.push(`BT /${font} ${size} Tf ${x} ${y} Td (${esc(s)}) Tj ET`);
    // Watermark (light grey, diagonal) identifies the person and time of export.
    ops.push("q 0.88 g");
    ops.push(`BT /F2 28 Tf 0.866 0.5 -0.5 0.866 170 140 Tm (${esc(t.watermark)}) Tj ET`);
    ops.push("Q 0 g");
    let y = topY;
    text(MARGIN, y, 13, t.title, "F2");
    y -= 16;
    if (t.subtitle) {
      text(MARGIN, y, 8, t.subtitle);
      y -= LINE_H;
    }
    text(MARGIN, y, 7, t.meta);
    y -= LINE_H * 1.6;
    text(MARGIN, y, FONT_SIZE, header);
    y -= LINE_H * 0.8;
    text(MARGIN, y, FONT_SIZE, rule);
    y -= LINE_H;
    for (const r of rows) {
      text(MARGIN, y, FONT_SIZE, r);
      y -= LINE_H;
    }
    if (pi === chunks.length - 1) {
      y -= LINE_H * 0.5;
      for (const n of notes) {
        text(MARGIN, y, 6.5, n);
        y -= LINE_H * 0.9;
      }
    }
    text(MARGIN, MARGIN - 14, 6.5, `${t.watermark}  |  Page ${pi + 1} of ${chunks.length}`);
    return ops.join("\n");
  });

  // Object layout: 1 catalog, 2 pages, 3 Courier, 4 Courier-Bold, then (page, content) pairs.
  const objects: string[] = [];
  const pageIds = pageStreams.map((_, i) => 5 + i * 2);
  objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
  objects[2] = `<< /Type /Pages /Kids [${pageIds.map((id) => `${id} 0 R`).join(" ")}] /Count ${pageIds.length} >>`;
  objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>";
  objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>";
  pageStreams.forEach((stream, i) => {
    const pageId = pageIds[i];
    objects[pageId] = `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${PAGE_W} ${PAGE_H}] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ${pageId + 1} 0 R >>`;
    objects[pageId + 1] = `<< /Length ${latin1Length(stream)} >>\nstream\n${stream}\nendstream`;
  });

  let out = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
  const offsets: number[] = [];
  for (let id = 1; id < objects.length; id++) {
    offsets[id] = latin1Length(out);
    out += `${id} 0 obj\n${objects[id]}\nendobj\n`;
  }
  const xref = latin1Length(out);
  out += `xref\n0 ${objects.length}\n0000000000 65535 f \n`;
  for (let id = 1; id < objects.length; id++) out += `${String(offsets[id]).padStart(10, "0")} 00000 n \n`;
  out += `trailer\n<< /Size ${objects.length} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
  return toLatin1Bytes(out);
}

function latin1Length(s: string): number {
  return s.length; // every character is kept within Latin-1 by esc(), so 1 byte each
}

function toLatin1Bytes(s: string): Uint8Array {
  const bytes = new Uint8Array(s.length);
  for (let i = 0; i < s.length; i++) bytes[i] = s.charCodeAt(i) & 0xff;
  return bytes;
}

export function bytesToBase64(bytes: Uint8Array): string {
  let bin = "";
  for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
  return btoa(bin);
}

export function base64ToBytes(b64: string): Uint8Array {
  const bin = atob(b64);
  const out = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
  return out;
}
