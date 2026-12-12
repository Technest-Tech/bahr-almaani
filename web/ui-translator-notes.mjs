/**
 * Notes to the translator (2026-11-25): the PM writes one on a claimed project, the
 * translator sees it on their file card marked «جديدة», and the PM sees it read.
 * Env: API, WEB, OUT, PROJECT (a project translator1 holds), CHROME.
 */
import { chromium } from "playwright-core";
import { mkdirSync } from "node:fs";

const API = process.env.API ?? "http://localhost:8000/api/v1";
const WEB = process.env.WEB ?? "http://localhost:3000";
const OUT = process.env.OUT ?? "rt-shots";
const PROJECT = process.env.PROJECT;
const CHROME = process.env.CHROME ?? "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome";
mkdirSync(OUT, { recursive: true });

const login = async (email) =>
  (await (await fetch(`${API}/auth/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify({ email, password: "password" }),
  })).json()).token;

const errors = [];
const browser = await chromium.launch({ executablePath: CHROME, headless: true });
async function open(token, path, options = {}) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, ...options });
  await context.addInitScript((t) => {
    try { localStorage.setItem("bahr_token", t); } catch {}
    document.addEventListener("DOMContentLoaded", () => {
      const style = document.createElement("style");
      style.textContent = "nextjs-portal{display:none!important}";
      document.head.appendChild(style);
    });
  }, token);
  const page = await context.newPage();
  page.on("pageerror", (e) => errors.push(e.message));
  await page.goto(`${WEB}${path}`, { waitUntil: "networkidle" });
  await page.waitForTimeout(1200);
  return { context, page };
}

try {
  const pm = await login("admin@bahr.local");
  const { context: pc, page: p } = await open(pm, `/projects/${PROJECT}`);
  const card = p.locator("div", { has: p.getByText("ملاحظات للمترجم", { exact: true }) }).last();
  await p.getByLabel("ملاحظة للمترجم").fill("الاسم في جواز السفر «محمد» وليس «محمود» — راجع الصفحة الأولى.");
  await p.getByRole("button", { name: "إرسال", exact: true }).click();
  await p.waitForTimeout(1500);
  await p.getByText("ملاحظات للمترجم", { exact: true }).scrollIntoViewIfNeeded();
  await p.screenshot({ path: `${OUT}/notes-1-pm-sent.png` });

  const translator = await login("translator1@bahr.local");
  const { context: tc, page: t } = await open(translator, "/portal");
  await t.getByText("ملاحظات من مدير المشروع").scrollIntoViewIfNeeded();
  await t.screenshot({ path: `${OUT}/notes-2-translator.png` });
  const { context: tm, page: tmob } = await open(translator, "/portal", { viewport: { width: 390, height: 844 } });
  await tmob.getByText("ملاحظات من مدير المشروع").scrollIntoViewIfNeeded();
  await tmob.screenshot({ path: `${OUT}/notes-3-translator-mobile.png` });
  await tm.close();
  await tc.close();

  await p.reload({ waitUntil: "networkidle" });
  await p.waitForTimeout(1200);
  await p.getByText("ملاحظات للمترجم", { exact: true }).scrollIntoViewIfNeeded();
  await p.screenshot({ path: `${OUT}/notes-4-pm-read.png` });
  const { context: dc, page: d } = await open(pm, `/projects/${PROJECT}`, { colorScheme: "dark" });
  await d.getByText("ملاحظات للمترجم", { exact: true }).scrollIntoViewIfNeeded();
  await d.screenshot({ path: `${OUT}/notes-5-pm-dark.png` });
  await dc.close();
  await pc.close();
  void card;
} finally {
  await browser.close();
  console.log(errors.length ? `PAGE ERRORS:\n${errors.join("\n")}` : "no page errors");
}
