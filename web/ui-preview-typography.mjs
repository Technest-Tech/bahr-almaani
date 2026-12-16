/**
 * Font and size chosen in «معاينة» (2026-12-16): the translator picks them in the
 * preview, they reach the PM, the PM changes them, and the final matches the preview.
 *
 * Needs a project held by translator1 and a converter with docker/fonts mounted. It
 * APPROVES, which writes finals to storage — run it against a copied DB and storage.
 * Env: DOCX (a Word file to deliver), API, WEB, CHROME, OUT.
 */
import { chromium } from "playwright-core";
import { mkdirSync, writeFileSync } from "node:fs";

const API = process.env.API ?? "http://localhost:8000/api/v1";
const WEB = process.env.WEB ?? "http://localhost:3000";
const OUT = process.env.OUT ?? "rt-shots";
const CHROME = process.env.CHROME ?? "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome";
mkdirSync(OUT, { recursive: true });

const login = async (email) =>
  (await (await fetch(`${API}/auth/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify({ email, password: "password" }),
  })).json()).token;
const raw = (token, path, init = {}) =>
  fetch(`${API}${path}`, { ...init, headers: { Accept: "application/json", Authorization: `Bearer ${token}` } });
const call = async (token, path, init) => (await raw(token, path, init)).json();

const errors = [];
const browser = await chromium.launch({ executablePath: CHROME, headless: true });
async function open(token, path, options = {}) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, ...options });
  await context.addInitScript((t) => {
    localStorage.setItem("bahr_token", t);
    const style = document.createElement("style");
    style.textContent = "nextjs-portal{display:none!important}";
    document.addEventListener("DOMContentLoaded", () => document.head.appendChild(style));
  }, token);
  const page = await context.newPage();
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  page.on("pageerror", (e) => errors.push(e.message));
  await page.goto(`${WEB}${path}`, { waitUntil: "networkidle" });
  await page.waitForTimeout(1200);
  return { context, page };
}

const top = (page) => page.getByRole("dialog").last();
const done = (page) => top(page).getByRole("button", { name: "تم", exact: true });
/** «تم» is enabled only once the current choice has been rendered. */
async function settled(page) {
  await page.waitForFunction(() => {
    const button = [...document.querySelectorAll('[role="dialog"] button')].filter((b) => b.textContent.trim() === "تم").pop();
    return button && !button.disabled;
  }, null, { timeout: 60000 });
  await page.waitForTimeout(1500);
}
async function pickFont(page, name) {
  await top(page).getByRole("combobox", { name: "الخط" }).click();
  await page.getByRole("option", { name }).click();
}

try {
  const translator = await login("translator1@bahr.local");
  const projectId = (await call(translator, "/portal/current")).data?.project?.id;
  if (!projectId) throw new Error("translator1 holds nothing");

  const { context: tContext, page: t } = await open(translator, "/portal");
  await t.locator('input[type="file"][multiple]').first().setInputFiles(process.env.DOCX);
  await t.getByRole("dialog").waitFor();
  await t.waitForTimeout(1500);
  await t.getByRole("button", { name: "معاينة وضبط الخط" }).click();
  await settled(t);
  await t.screenshot({ path: `${OUT}/1-preview-own.png` });
  await pickFont(t, "Sakkal Majalla");
  await top(t).getByRole("button", { name: "تكبير الخط" }).click();
  await top(t).getByRole("button", { name: "تكبير الخط" }).click();
  await t.waitForTimeout(300);
  console.log("done is off while rendering:", await done(t).isDisabled());
  await settled(t);
  await t.screenshot({ path: `${OUT}/2-preview-majalla.png` });
  await done(t).click();
  await t.waitForTimeout(500);
  await t.screenshot({ path: `${OUT}/3-window.png` });
  await t.getByRole("button", { name: "تسليم", exact: true }).click();
  await t.waitForTimeout(4000);
  await tContext.close();

  const pm = await login("admin@bahr.local");
  await call(pm, `/projects/${projectId}/review/open`, { method: "POST" });
  const delivered = (await call(pm, `/projects/${projectId}`)).data.files.filter((f) => f.category === "deliverable");
  console.log("delivered:", delivered.map((f) => JSON.stringify(f.certification)).join(" "));

  const { context: pContext, page: p } = await open(pm, `/projects/${projectId}`);
  let preview = null;
  p.on("response", async (r) => {
    if (r.url().endsWith("/preview") && r.ok()) preview = Buffer.from(await r.body());
  });
  await p.getByRole("button", { name: "اعتماد وإنهاء" }).first().click();
  await p.waitForTimeout(2000);
  await p.screenshot({ path: `${OUT}/4-approve.png` });
  await p.getByRole("button", { name: "معاينة وضبط الخط" }).click();
  await settled(p);
  await pickFont(p, "Times New Roman");
  await top(p).getByRole("button", { name: "تصغير الخط" }).click();
  await settled(p);
  await p.screenshot({ path: `${OUT}/5-approve-preview.png` });
  writeFileSync(`${OUT}/preview.pdf`, preview);
  await done(p).click();

  for (const [name, options] of [
    ["6-mobile", { viewport: { width: 390, height: 844 } }],
    ["7-dark", { colorScheme: "dark" }],
  ]) {
    const { context, page } = await open(pm, `/projects/${projectId}`, options);
    await page.getByRole("button", { name: "اعتماد وإنهاء" }).first().click();
    await page.waitForTimeout(2000);
    await page.getByRole("button", { name: "معاينة وضبط الخط" }).click();
    await settled(page);
    await page.screenshot({ path: `${OUT}/${name}.png` });
    await context.close();
  }

  await p.getByRole("dialog").getByRole("button", { name: "اعتماد وإنهاء" }).click();
  await p.waitForTimeout(10000);
  const after = (await call(pm, `/projects/${projectId}`)).data;
  console.log("after:", after.status, after.merge_error ?? "no merge error");
  const final = await raw(pm, `/projects/${projectId}/final-file`);
  console.log("final:", final.status);
  writeFileSync(`${OUT}/final.pdf`, Buffer.from(await final.arrayBuffer()));
  await pContext.close();
} finally {
  await browser.close();
  console.log(errors.length ? `CONSOLE ERRORS:\n${errors.join("\n")}` : "no console errors");
}
