import { describe, expect, it } from "vitest";
import { blockedExtension, validLink } from "./work";

describe("upload rules", () => {
  it("blocks server-side scripts, also behind a harmless last extension", () => {
    for (const [name, ext] of [
      ["shell.php", "php"], ["Page.ASPX", "aspx"], ["tool.py", "py"], ["run.pl", "pl"], ["x.phtml", "phtml"],
      ["photo.php.jpg", "php"], ["report.py.pdf", "py"], [".htaccess", "htaccess"], ["setup.exe", "exe"], ["pack.rar", "rar"], ["trick.php.", "php"],
    ]) {
      expect(blockedExtension(name)).toBe(ext);
    }
  });

  it("accepts ordinary design files", () => {
    for (const name of ["logo.final.v2.png", "python-course-cover.png", "brief.pdf", "icons.svg", "source.zip", "README"]) {
      expect(blockedExtension(name)).toBeNull();
    }
  });

  it("accepts only absolute http(s) links", () => {
    expect(validLink("https://www.figma.com/file/abc/Icons")).toBe(true);
    expect(validLink("http://drive.example.com/folder?id=1")).toBe(true);
    for (const bad of ["javascript:alert(1)", "data:text/html,x", "figma.com/file", "https://exa mple.com", "ftp://files.example.com", "https://localhost/x", ""]) {
      expect(validLink(bad)).toBe(false);
    }
  });
});
