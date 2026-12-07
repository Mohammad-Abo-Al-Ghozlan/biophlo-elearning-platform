import assert from "node:assert/strict";
import test from "node:test";
import { ApiError, apiAsset, apiData, apiRequest, hostedPlayerUrl, signedDownload, xsrfToken } from "../../src/lib/api.ts";
import { brandImage, contentPath } from "../../src/lib/siteContent.ts";

const json = (value, init = {}) => new Response(JSON.stringify(value), { ...init, headers: { "Content-Type": "application/json", ...init.headers } });

test("rejects untrusted navigation and keeps signed file paths intact", async (t) => {
  t.mock.method(globalThis, "fetch", () => assert.fail("Untrusted requests must not leave this client"));
  const previous = Object.getOwnPropertyDescriptor(globalThis, "window");
  Object.defineProperty(globalThis, "window", { configurable: true, value: { location: { origin: "https://biophlo.example.test" } } });
  t.after(() => previous ? Object.defineProperty(globalThis, "window", previous) : Reflect.deleteProperty(globalThis, "window"));

  for (const unsafe of ["//untrusted.example.test/api/v1/me", "https://untrusted.example.test/api/v1/me", "/\\untrusted.example.test/api/v1/me", "/api/v1/../../login"]) {
    await assert.rejects(apiRequest(unsafe), ApiError);
    assert.equal(apiAsset(unsafe), undefined);
  }
  assert.equal(signedDownload("https://biophlo.example.test/api/v1/courses/demo/preview/synthetic?expires=1&signature=fixture"), "/api/v1/courses/demo/preview/synthetic?expires=1&signature=fixture");
  assert.equal(signedDownload("https://untrusted.example.test/api/v1/download?signature=fixture"), undefined);
  assert.equal(contentPath("/resources#workbooks"), "/resources#workbooks");
  assert.equal(contentPath("//untrusted.example.test"), undefined);
  assert.equal(brandImage("../private/file"), undefined);
  assert.equal(hostedPlayerUrl("https://cloud.scorm.com/api/cloud/registration/launch/synthetic", "https://cloud.scorm.com"), "https://cloud.scorm.com/api/cloud/registration/launch/synthetic");
  for (const invalid of ["https://cloud.scorm.com.example.test/api/cloud/registration/launch/synthetic", "https://cloud.scorm.com/other", "https://user@cloud.scorm.com/api/cloud/registration/launch/synthetic"]) {
    assert.equal(hostedPlayerUrl(invalid, "https://cloud.scorm.com"), undefined);
  }
});

test("reads the specific XSRF cookie and refreshes only a rejected write", async (t) => {
  assert.equal(xsrfToken("key=one; XSRF-TOKEN=abc%2B%3D; other=two"), "abc+=");
  assert.equal(xsrfToken("OTHER-XSRF-TOKEN=abc; XSRF-TOKEN=%INVALID"), undefined);
  const previous = Object.getOwnPropertyDescriptor(globalThis, "document");
  const document = { cookie: "XSRF-TOKEN=stale" };
  Object.defineProperty(globalThis, "document", { configurable: true, value: document });
  t.after(() => previous ? Object.defineProperty(globalThis, "document", previous) : Reflect.deleteProperty(globalThis, "document"));
  const writes = [];
  const fetch = t.mock.method(globalThis, "fetch", async (path, options) => {
    assert.equal(options.credentials, "same-origin");
    assert.equal(options.redirect, "error");
    if (path === "/sanctum/csrf-cookie") {
      document.cookie = "XSRF-TOKEN=fresh";
      return new Response(null, { status: 204 });
    }
    writes.push(options.body);
    assert.equal(path, "/api/v1/example");
    assert.equal(options.headers.get("X-XSRF-TOKEN"), writes.length === 1 ? "stale" : "fresh");
    return writes.length === 1 ? json({ message: "CSRF token mismatch." }, { status: 419 }) : json({ data: { saved: true } });
  });
  assert.deepEqual(await apiData("/api/v1/example", { method: "POST", body: { request_id: "fixture-operation" } }), { saved: true });
  assert.equal(fetch.mock.callCount(), 3);
  assert.equal(writes[0], writes[1]);
});

test("keeps backend and connection errors visible instead of falling back to demo data", async (t) => {
  t.mock.method(globalThis, "fetch", async () => json({ message: "Sign in required" }, { status: 401, headers: { "X-Request-ID": "fixture" } }));
  await assert.rejects(apiData("/api/v1/me"), (error) => error.status === 401 && error.requestId === "fixture");
  t.mock.restoreAll();
  t.mock.method(globalThis, "fetch", async () => new Response("<html>SPA</html>", { status: 200, headers: { "Content-Type": "text/html" } }));
  await assert.rejects(apiData("/api/v1/me"), /did not return JSON/);
  t.mock.restoreAll();
  t.mock.method(globalThis, "fetch", async () => { throw new TypeError("Network unavailable"); });
  await assert.rejects(apiData("/api/v1/me"), (error) => error.status === 0 && /Cannot reach/.test(error.message));
});
