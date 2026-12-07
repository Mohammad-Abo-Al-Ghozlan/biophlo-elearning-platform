const apiPrefix = "/api/v1";
const webActions = new Set(["/login", "/logout", "/register", "/forgot-password", "/reset-password",
  "/email/verification-notification", "/mfa/setup", "/mfa/confirm", "/mfa/challenge", "/mfa/recovery-codes", "/mfa"]);

export const apiMode = import.meta.env?.VITE_BIOPHLO_API_MODE === "true";
export type PageMeta = { page: number; per_page: number; total: number; unread_count?: number };
export type ApiPage<T> = { data: T[]; meta: PageMeta };
export type Identity = { id: string; name: string; email: string; email_verified: boolean; roles: string[] };
export type ApiOptions = { method?: "GET" | "POST" | "PATCH" | "PUT" | "DELETE"; body?: object; signal?: AbortSignal };

export class ApiError extends Error {
  readonly status: number;
  readonly requestId?: string;
  readonly fields?: Record<string, string[]>;

  constructor(status: number, message: string, requestId?: string, fields?: Record<string, string[]>) {
    super(message);
    this.name = "ApiError";
    this.status = status;
    this.requestId = requestId;
    this.fields = fields;
  }
}

const unsafeUrlCharacter = (value: string) => Array.from(value).some((c) => c.charCodeAt(0) <= 32 || c.charCodeAt(0) === 127 || c === "\\");

function safeRelative(path: string) {
  if (!path.startsWith("/") || path.startsWith("//") || unsafeUrlCharacter(path)) return null;
  const url = new URL(path, "https://biophlo.invalid");
  return url.origin === "https://biophlo.invalid" && !url.hash ? url : null;
}

export function apiAsset(path: unknown) {
  if (typeof path !== "string") return undefined;
  const url = safeRelative(path);
  return url?.pathname.startsWith(`${apiPrefix}/`) ? `${url.pathname}${url.search}` : undefined;
}

export function signedDownload(value: unknown) {
  if (typeof value !== "string") return undefined;
  try {
    const resolved = new URL(value, window.location.origin);
    if (resolved.origin !== window.location.origin || resolved.username || resolved.password) return undefined;
    return apiAsset(resolved.pathname + resolved.search);
  } catch {
    return undefined;
  }
}

export function hostedPlayerUrl(value: unknown, claimedOrigin: unknown) {
  if (typeof value !== "string" || claimedOrigin !== "https://cloud.scorm.com" || unsafeUrlCharacter(value)) return undefined;
  try {
    const url = new URL(value);
    if (url.origin === claimedOrigin && !url.username && !url.password && url.pathname.startsWith("/api/cloud/registration/launch/")) return url.href;
  } catch {
    // Reject malformed links rather than navigating the learner away from BIOPHLO.
  }
  return undefined;
}

export function xsrfToken(cookie: string) {
  const match = /(?:^|;\s*)XSRF-TOKEN=([^;]+)/.exec(cookie);
  try {
    return match ? decodeURIComponent(match[1]) : undefined;
  } catch {
    return undefined;
  }
}

const requestDefaults = {
  credentials: "same-origin", cache: "no-store", redirect: "error", referrerPolicy: "same-origin", referrer: "/",
} as const;
let csrfRequest: Promise<void> | undefined;

async function initCsrf() {
  if (!csrfRequest) {
    csrfRequest = (async () => {
      const response = await fetch("/sanctum/csrf-cookie", { ...requestDefaults, headers: { Accept: "application/json" } });
      if (!response.ok) throw new ApiError(response.status, "Could not initialize a secure session.");
    })().finally(() => { csrfRequest = undefined; });
  }
  await csrfRequest;
}

export async function apiRequest<T>(path: string, options: ApiOptions = {}): Promise<T> {
  const method = options.method ?? "GET";
  const target = safeRelative(path);
  if (!target || (!target.pathname.startsWith(`${apiPrefix}/`) && !(method !== "GET" && webActions.has(target.pathname)))) {
    throw new ApiError(0, "That address is not part of the BIOPHLO API.");
  }
  const send = async (retry = false): Promise<T> => {
    const headers = new Headers({ Accept: "application/json" });
    const multipart = options.body instanceof FormData;
    if (method !== "GET") {
      if (retry || !xsrfToken(document.cookie)) await initCsrf();
      const token = xsrfToken(document.cookie);
      if (!token) throw new ApiError(419, "Your browser is blocking the secure session cookie.");
      headers.set("X-XSRF-TOKEN", token);
      if (options.body && !multipart) headers.set("Content-Type", "application/json");
    }
    const response = await fetch(`${target.pathname}${target.search}`, {
      ...requestDefaults, method, headers, signal: options.signal,
      body: multipart ? options.body as FormData : options.body ? JSON.stringify(options.body) : undefined,
    });
    // Laravel rejects invalid CSRF before executing the handler, so this retry cannot duplicate a write.
    if (response.status === 419 && method !== "GET" && !retry) return send(true);
    if (response.status === 204) return undefined as T;
    if (!response.headers.get("content-type")?.includes("application/json")) {
      throw new ApiError(response.status, "The Laravel API did not return JSON. Check the same-origin proxy.");
    }
    const value = await response.json();
    if (!response.ok) {
      throw new ApiError(response.status,
        typeof value?.message === "string" ? value.message : "BIOPHLO could not complete that request.",
        response.headers.get("X-Request-ID") ?? undefined, value?.errors);
    }
    return value as T;
  };
  try {
    return await send();
  } catch (error) {
    if (error instanceof ApiError || options.signal?.aborted) throw error;
    throw new ApiError(0, "Cannot reach the BIOPHLO API. Check that Laravel and the local proxy are running.");
  }
}

export async function apiData<T>(path: string, options?: ApiOptions) {
  return (await apiRequest<{ data: T }>(path, options)).data;
}

export const currentIdentity = (signal?: AbortSignal) => apiData<Identity>("/api/v1/me", { signal });
export const isStaff = (identity: Identity) => identity.roles.some((role) => ["owner", "admin", "instructor"].includes(role));

export function routeKey(value: string | undefined) {
  return value && /^[A-Za-z0-9-]{1,80}$/.test(value) ? value : undefined;
}

export function requestId() {
  return window.crypto.randomUUID();
}

export const field = (data: FormData, key: string) => String(data.get(key) ?? "");
export const when = (value?: string | null) => value ? new Date(value).toLocaleString() : "—";

export async function uploadMedia(file: File, purpose: "badge_artwork" | "public_image" | "private_document" | "support_document") {
  if (file.size === 0) throw new ApiError(422, "Choose a file.");
  const intent = await apiData<{ upload_url: string }>("/api/v1/admin/media/uploads", {
    method: "POST", body: { purpose, mime_type: file.type, size_bytes: file.size },
  });
  const target = apiAsset(intent.upload_url);
  if (!target?.startsWith("/api/v1/admin/media/uploads/")) throw new ApiError(0, "The server returned an invalid upload address.");
  const payload = new FormData();
  payload.set("file", file);
  return apiData<{ id: string; status: string }>(target, { method: "POST", body: payload });
}
