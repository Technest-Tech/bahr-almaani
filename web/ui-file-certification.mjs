/**
 * Per-file certification (2026-11-14): the translator picks each file of the round and
 * chooses letterhead / seal / both and the pages; the PM's approval opens on it.
 *
 * Needs a project held by translator1 — the session's scratchpad prep script makes one
 * in a copy of the dev DB. Env: API (default http://localhost:8000/api/v1), WEB
 * (default http://localhost:3000), CHROME (system Chrome), OUT, UPLOADS (a folder with
 * "source - passport.pdf" and "ترجمة جواز السفر.pdf"). APPROVE=1 also approves — which
 * replaces the project's final PDFs in storage, so only on a throwaway project.
 */
import { chromium } from "playwright-core";
import { mkdirSync } from "node:fs";
import { join } from "node:path";

const API = process.env.API ?? "http://localhost:8000/api/v1";
const WEB = process.env.WEB ?? "http://localhost:3000";
const OUT = process.env.OUT ?? "rt-shots";
const UPLOADS = process.env.UPLOADS;
const CHROME = process.env.CHROME ?? "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome";
mkdirSync(OUT, { recursive: true });

const login = async (email) =>
  (await (await fetch(`${API}/auth/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json" },
    body: JSON.stringify({ email, password: "password" }),
  })).json()).token;
const call = async (token, path, init = {}) =>
  (await fetch(`${API}${path}`, {
    ...init,
    headers: { Accept: "application/json", Authorization: `Bearer ${token}`, ...(init.headers ?? {}) },
  })).json();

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

try {
  // ── Translator: deliver a source and a target ─────────────────────────────
  const translator = await login("translator1@bahr.local");
  const current = await call(translator, "/portal/current");
  const projectId = current.data?.project?.id;
  if (!projectId) throw new Error("translator1 holds nothing — run the prep script");

  const { context: tContext, page: t } = await open(translator, "/portal");
  await t.locator('input[type="file"][multiple]').first().setInputFiles([
    join(UPLOADS, "source - passport.pdf"),
    join(UPLOADS, "ترجمة جواز السفر.pdf"),
  ]);
  const deliver = t.getByRole("dialog");
  await deliver.waitFor();
  await t.waitForTimeout(1500);
  await t.screenshot({ path: `${OUT}/1-deliver-source.png` });

  await deliver.locator("nav button").nth(1).click();
  await t.waitForTimeout(500);
  await t.screenshot({ path: `${OUT}/2-deliver-target.png` });

  // Letterhead on chosen pages only, typed on an Arabic keyboard.
  await deliver.getByRole("button", { name: "صفحات محددة" }).first().click();
  await deliver.getByPlaceholder("مثال: 1-3، 5").fill("١-٣، ٥");
  await t.waitForTimeout(300);
  await t.screenshot({ path: `${OUT}/3-deliver-target-pages.png` });

  // The seal positioner, on the page as the target will be certified.
  await deliver.getByRole("button", { name: /ضبط موضع/ }).first().click();
  await t.waitForTimeout(6000);
  await t.screenshot({ path: `${OUT}/4-deliver-positioner.png` });
  await t.getByRole("dialog").last().getByRole("button", { name: "إلغاء" }).click();
  await t.waitForTimeout(400);

  // «معاينة»: the target as it will be certified (watermarked for the translator).
  await deliver.getByRole("button", { name: "معاينة", exact: true }).click();
  await t.getByRole("dialog").last().locator("iframe").waitFor({ timeout: 60000 });
  await t.waitForTimeout(2500);
  await t.screenshot({ path: `${OUT}/4b-deliver-preview.png` });
  await t.keyboard.press("Escape");
  await t.waitForTimeout(400);

  await deliver.getByRole("button", { name: "تسليم", exact: true }).click();
  await t.waitForTimeout(4000);
  await t.screenshot({ path: `${OUT}/5-delivered.png` });
  await tContext.close();

  // ── PM: open the review, then the approval dialog ─────────────────────────
  const pm = await login("admin@bahr.local");
  await call(pm, `/projects/${projectId}/review/open`, { method: "POST" });
  const project = (await call(pm, `/projects/${projectId}`)).data;
  for (const file of project.files.filter((f) => f.category === "deliverable")) {
    console.log(`delivered ${file.original_name}: ${JSON.stringify(file.certification)} placements=${JSON.stringify(file.stamp_placements)}`);
  }

  const { context: pContext, page: p } = await open(pm, `/projects/${projectId}`);
  await p.screenshot({ path: `${OUT}/6-project-page.png`, fullPage: true });
  await p.getByRole("button", { name: "اعتماد وإنهاء" }).first().click();
  const approve = p.getByRole("dialog");
  await approve.waitFor();
  await p.waitForTimeout(2000);
  await p.screenshot({ path: `${OUT}/7-approve-source.png` });
  await approve.locator("nav button").nth(1).click();
  await p.waitForTimeout(600);
  await p.screenshot({ path: `${OUT}/8-approve-target.png` });

  await approve.getByRole("button", { name: "معاينة", exact: true }).click();
  await p.getByRole("dialog").last().locator("iframe").waitFor({ timeout: 60000 });
  await p.waitForTimeout(2500);
  await p.screenshot({ path: `${OUT}/8b-approve-preview.png` });
  await p.keyboard.press("Escape");
  await p.waitForTimeout(400);

  // Phone width and dark mode, same dialog.
  for (const [name, options] of [
    ["9-approve-mobile", { viewport: { width: 390, height: 844 } }],
    ["10-approve-dark", { colorScheme: "dark" }],
  ]) {
    const { context, page } = await open(pm, `/projects/${projectId}`, options);
    await page.getByRole("button", { name: "اعتماد وإنهاء" }).first().click();
    await page.waitForTimeout(2500);
    await page.screenshot({ path: `${OUT}/${name}.png` });
    await context.close();
  }

  if (process.env.APPROVE !== "1") {
    console.log("stopping before approval (APPROVE=1 to approve)");
    await pContext.close();
    process.exit(0);
  }

  await approve.getByRole("button", { name: "اعتماد وإنهاء" }).click();
  await p.waitForTimeout(12000);
  const after = (await call(pm, `/projects/${projectId}`)).data;
  const finals = after.files.filter((f) => f.category === "final");
  console.log(
    `after approval: status=${after.status} letterhead=${after.letterhead?.name ?? "—"} ` +
      `stamps=${after.stamps?.map((s) => s.name).join(" + ") || "—"} finals=${finals.map((f) => f.original_name).join(", ")} ` +
      `merge_error=${after.merge_error ?? "—"}`,
  );
  for (const file of after.files.filter((f) => f.category === "deliverable")) {
    console.log(`approved ${file.original_name}: ${JSON.stringify(file.certification)}`);
  }
  await p.reload({ waitUntil: "networkidle" });
  await p.waitForTimeout(1500);
  await p.screenshot({ path: `${OUT}/11-completed.png`, fullPage: true });
  await pContext.close();
} finally {
  await browser.close();
  console.log(errors.length ? `CONSOLE ERRORS:\n${errors.join("\n")}` : "no console errors");
}
