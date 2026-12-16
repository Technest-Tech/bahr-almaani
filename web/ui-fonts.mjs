/**
 * Uploading the office's fonts (2026-12-16): letterheads page → «الخطوط».
 * Needs the converter to mount the API's `fonts` disk, and a running queue.
 * Env: FONTS (comma-separated paths), API, WEB, CHROME, OUT.
 */
import { chromium } from "playwright-core";
import { mkdirSync } from "node:fs";

const API = process.env.API ?? "http://localhost:8000/api/v1";
const WEB = process.env.WEB ?? "http://localhost:3000";
const OUT = process.env.OUT ?? "rt-shots";
const CHROME = process.env.CHROME ?? "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome";
mkdirSync(OUT, { recursive: true });

const { token } = await (await fetch(`${API}/auth/login`, {
  method: "POST",
  headers: { "Content-Type": "application/json", Accept: "application/json" },
  body: JSON.stringify({ email: "admin@bahr.local", password: "password" }),
})).json();
const browser = await chromium.launch({ executablePath: CHROME, headless: true });
try {
  for (const [name, options] of [["desktop", { viewport: { width: 1440, height: 1000 } }], ["mobile-dark", { viewport: { width: 390, height: 844 }, colorScheme: "dark" }]]) {
    const context = await browser.newContext(options);
    await context.addInitScript((t) => {
      localStorage.setItem("bahr_token", t);
      const style = document.createElement("style");
      style.textContent = "nextjs-portal{display:none!important}";
      document.addEventListener("DOMContentLoaded", () => document.head.appendChild(style));
    }, token);
    const page = await context.newPage();
    page.on("pageerror", (e) => console.log("page error:", e.message));
    await page.goto(`${WEB}/letterheads`, { waitUntil: "networkidle" });
    const section = page.locator("section", { has: page.getByRole("heading", { name: "الخطوط" }) });
    if (name === "desktop") {
      await section.locator('input[type="file"]').setInputFiles(process.env.FONTS.split(","));
      await page.waitForTimeout(1500);
      await section.scrollIntoViewIfNeeded();
      await page.screenshot({ path: `${OUT}/fonts-uploading.png` });
      await section.getByText("جارٍ التجهيز").first().waitFor({ state: "detached", timeout: 120000 });
    }
    await page.waitForTimeout(800);
    await section.scrollIntoViewIfNeeded();
    await page.screenshot({ path: `${OUT}/fonts-${name}.png` });
    console.log(name, (await section.innerText()).replace(/\n+/g, " | "));
    await context.close();
  }
} finally {
  await browser.close();
}
