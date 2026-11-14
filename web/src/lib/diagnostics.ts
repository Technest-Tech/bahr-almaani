/**
 * What the browser can tell about the moment something went wrong, kept quietly
 * in memory so a bug report carries it without the reporter having to know it:
 * the last console errors, the last failed API calls, the last pages visited.
 *
 * Nothing leaves the page until someone sends a report — this is a ring buffer,
 * not telemetry.
 */

export interface ErrorEntry {
  message: string;
  source?: string;
  at: string;
}

export interface RequestEntry {
  method: string;
  path: string;
  status: number;
  message: string;
  at: string;
}

export interface TrailEntry {
  path: string;
  at: string;
}

const LIMIT = 20;
const errors: ErrorEntry[] = [];
const requests: RequestEntry[] = [];
const trail: TrailEntry[] = [];
let installed = false;

function push<T>(list: T[], entry: T): void {
  list.push(entry);
  if (list.length > LIMIT) list.splice(0, list.length - LIMIT);
}

function now(): string {
  return new Date().toISOString();
}

function describe(value: unknown): string {
  if (value instanceof Error) {
    const stack = value.stack?.split("\n").slice(0, 4).join("\n");
    return stack && stack.includes(value.message) ? stack : `${value.name}: ${value.message}`;
  }
  if (typeof value === "string") return value;
  try {
    return JSON.stringify(value);
  } catch {
    return String(value);
  }
}

function recordError(message: string, source?: string): void {
  push(errors, { message: message.slice(0, 1500), ...(source ? { source } : {}), at: now() });
}

/** Hooks console.error and the two uncaught-error events. Safe to call repeatedly. */
export function installDiagnostics(): void {
  if (installed || typeof window === "undefined") return;
  installed = true;

  const original = console.error.bind(console);
  console.error = (...args: unknown[]) => {
    recordError(args.map(describe).join(" "), "console.error");
    original(...args);
  };

  window.addEventListener("error", (event) => {
    const where = event.filename ? `${event.filename}:${event.lineno}:${event.colno}` : undefined;
    recordError(event.error ? describe(event.error) : event.message, where);
  });

  window.addEventListener("unhandledrejection", (event) => {
    recordError(describe(event.reason), "unhandledrejection");
  });
}

/** Called by the API client for every response that was not a success. */
export function recordFailedRequest(method: string, path: string, status: number, message: string): void {
  push(requests, {
    method: method.toUpperCase(),
    path,
    status,
    message: message.slice(0, 500),
    at: now(),
  });
}

export function recordNavigation(path: string): void {
  if (trail.at(-1)?.path === path) return;
  push(trail, { path, at: now() });
}

export function diagnosticsSummary(): { errors: number; requests: number } {
  return { errors: errors.length, requests: requests.length };
}

/** Everything the report carries about the reporter's browser and session. */
export function collectContext(): Record<string, unknown> {
  if (typeof window === "undefined") return {};

  const connection = (navigator as Navigator & { connection?: { effectiveType?: string } })
    .connection?.effectiveType;

  return {
    url: window.location.href,
    path: window.location.pathname + window.location.search,
    page_title: document.title,
    user_agent: navigator.userAgent,
    platform: navigator.platform,
    language: navigator.language,
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
    viewport: { width: window.innerWidth, height: window.innerHeight },
    screen: { width: window.screen.width, height: window.screen.height, dpr: window.devicePixelRatio },
    online: navigator.onLine,
    ...(connection ? { connection } : {}),
    theme: document.documentElement.classList.contains("dark") ? "dark" : "light",
    reported_at: now(),
    trail: [...trail],
    errors: [...errors],
    requests: [...requests],
  };
}
