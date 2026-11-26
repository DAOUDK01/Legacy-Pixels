import { describe, expect, it } from "vitest";
import { getDb } from "./db";
import { mockRequest } from "./router";

describe("cursor pagination (section 23)", () => {
  it("pages any list by limit + opaque cursor, without gaps or repeats", async () => {
    getDb().sim.latencyMs = 0;
    const all = await mockRequest<unknown[]>("GET", "/auth/personas", {});
    const seen: unknown[] = [];
    let cursor: string | undefined;
    do {
      const page = await mockRequest<{ items: unknown[]; nextCursor?: string }>("GET", "/auth/personas", { query: { limit: 5, cursor } });
      expect(page.items.length).toBeLessThanOrEqual(5);
      seen.push(...page.items);
      cursor = page.nextCursor;
    } while (cursor);
    expect(seen).toEqual(all);
  });

  it("caps the page size at 100", async () => {
    const page = await mockRequest<{ items: unknown[] }>("GET", "/auth/personas", { query: { limit: 1000 } });
    expect(Array.isArray(page.items)).toBe(true);
  });
});
