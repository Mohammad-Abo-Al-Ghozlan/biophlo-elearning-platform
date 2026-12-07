import assert from "node:assert/strict";
import { createHmac, randomUUID } from "node:crypto";

const base = "http://127.0.0.1:4173";
const password = process.env.BIOPHLO_BROWSER_FIXTURE_PASSWORD;
if (process.env.BIOPHLO_DISPOSABLE_BROWSER_DB !== "1" || !/^[a-f0-9]{48}$/.test(password ?? "")) {
  throw new Error("Run this smoke check through backend/scripts/verify-connected.sh only.");
}

function browser() {
  const jar = new Map();
  async function send(path, { method = "GET", body, expected = 200, csrf = method !== "GET" } = {}) {
    if (csrf && !jar.has("XSRF-TOKEN")) await send("/sanctum/csrf-cookie", { expected: 204 });
    const hasBody = body !== undefined;
    const response = await fetch(base + path, {
      method, redirect: "manual", signal: AbortSignal.timeout(8000), headers: {
        Accept: "application/json",
        Referer: base + "/",
        ...(method === "GET" ? {} : { Origin: base }),
        ...(jar.size ? { Cookie: Array.from(jar, ([key, value]) => `${key}=${value}`).join("; ") } : {}),
        ...(hasBody ? { "Content-Type": "application/json" } : {}),
        ...(csrf ? { "X-XSRF-TOKEN": decodeURIComponent(jar.get("XSRF-TOKEN")) } : {}),
      },
      body: hasBody ? JSON.stringify(body) : undefined,
    });
    for (const raw of response.headers.getSetCookie()) {
      const [pair] = raw.split(";");
      const at = pair.indexOf("=");
      if (at > 0 && pair.slice(at + 1)) jar.set(pair.slice(0, at), pair.slice(at + 1));
    }
    assert.equal(response.status, expected, `${method} ${path}: expected ${expected}`);
    return response.status === 204 ? undefined : response.json();
  }
  return { send };
}

function totp(secret) {
  let accumulator = 0, bits = 0;
  const key = [];
  for (const item of secret.replace(/=+$/, "")) {
    accumulator = (accumulator << 5) | "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567".indexOf(item);
    bits += 5;
    if (bits >= 8) { bits -= 8; key.push((accumulator >>> bits) & 255); }
  }
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const digest = createHmac("sha1", Buffer.from(key)).update(counter).digest();
  return String((digest.readUInt32BE(digest[19] & 15) & 0x7fffffff) % 1000000).padStart(6, "0");
}
const visitor = browser();
await visitor.send("/api/v1/me", { expected: 401 });
await visitor.send("/login", { method: "POST", body: {}, expected: 419, csrf: false });
const { data: catalog } = await visitor.send("/api/v1/courses");
assert.equal(catalog.length, 1);
assert.equal(catalog[0].slug, "fixture-cells");
const course = catalog[0].id;
await visitor.send("/api/v1/courses/fixture-ecosystems", { expected: 404 });
console.log("PASS public catalog, draft visibility, and CSRF");

const learner = browser();
const studentEmail = "learner-a@biophlo.example.test";
await learner.send("/login", { method: "POST", body: { email: studentEmail, password } });
const { data: identity } = await learner.send("/api/v1/me");
assert.deepEqual(identity.roles, ["learner"]);
await learner.send("/api/v1/admin/courses", { expected: 403 });
await learner.send("/api/v1/me/profile", { method: "PATCH", body: { display_name: "Local Browser Learner" } });
const { data: profile } = await learner.send("/api/v1/me/profile");
assert.equal(profile.display_name, "Local Browser Learner");

const staff = browser();
const { two_factor, enrollment_required } = await staff.send("/login", {
  method: "POST", expected: 202, body: { email: "publisher@biophlo.example.test", password },
});
assert.equal(two_factor && enrollment_required, true);
await staff.send("/api/v1/admin/courses", { expected: 401 });
const { data: factor } = await staff.send("/mfa/setup", { method: "POST", expected: 201 });
await staff.send("/mfa/confirm", { method: "POST", body: { code: totp(factor.secret) } });
const { data: admin } = await staff.send("/api/v1/me");
assert.deepEqual(admin.roles, ["admin"]);
const { data: draftCourse } = await staff.send("/api/v1/admin/courses", { method: "POST", expected: 201, body: {
  title: "Local smoke course", slug: "local-smoke-course", locale: "en", visibility: "unlisted", short_description: "A synthetic course for the release check.",
} });
await visitor.send("/api/v1/courses/local-smoke-course", { expected: 404 });
const { data: module } = await staff.send(`/api/v1/admin/courses/${draftCourse.id}/modules`, { method: "POST", expected: 201, body: { title: "Synthetic module" } });
await staff.send(`/api/v1/admin/modules/${module.id}/lessons`, { method: "POST", expected: 201, body: { title: "Synthetic lesson", type: "article", preview_enabled: false } });
const { data: draftOutline } = await staff.send(`/api/v1/admin/courses/${draftCourse.id}/outline`);
assert.equal(draftOutline.modules[0].lessons[0].title, "Synthetic lesson");
await staff.send(`/api/v1/admin/courses/${draftCourse.id}/publish`, { method: "POST", body: { action: "publish" } });
assert.equal((await visitor.send("/api/v1/courses/local-smoke-course")).data.title, draftCourse.title);
const { data: siteBefore } = await visitor.send("/api/v1/site");
const navigationPath = "/api/v1/admin/content/menus/navigation";
const { data: navigation } = await staff.send(navigationPath, { method: "PUT", body: { version: 0, links: [{ label: "Browse courses", target_path: "/courses" }] } });
assert.deepEqual((await visitor.send("/api/v1/site")).data.navigation, siteBefore.navigation);
await staff.send(`${navigationPath}/publish`, { method: "POST", body: { version: navigation.version } });
assert.deepEqual((await visitor.send("/api/v1/site")).data.navigation.links, [{ label: "Browse courses", target_path: "/courses" }]);
console.log("PASS authorized course outline, unlisted publication, and public CMS navigation");
await staff.send("/api/v1/admin/enrollments", { method: "POST", expected: 201, body: {
  learner_id: identity.id, course_id: course, reason: "staff_approval", request_id: randomUUID(),
} });
const { data: enrolled } = await learner.send(`/api/v1/me/courses/${course}`);
assert.equal(enrolled.access_active, true);
const { data: outline } = await learner.send(`/api/v1/me/courses/${course}/modules`);
assert.ok(outline.modules[0].lessons[0].title);
const { data: dashboard } = await learner.send("/api/v1/me/dashboard");
assert.equal(dashboard.accessible_courses, 1);
await learner.send("/api/v1/learning/launches", { method: "POST", expected: 503, body: { course_id: course, request_id: randomUUID() } });
console.log("PASS staff MFA, authorization, grant, learner course, and provider-off behavior");

const { data: ticket } = await learner.send("/api/v1/me/tickets", { method: "POST", expected: 201, body: {
  title: "Synthetic support request", body: "This ticket is a disposable fixture.", request_id: randomUUID(),
} });
const orphan = browser();
await orphan.send("/login", { method: "POST", body: { email: "learner-b@biophlo.example.test", password } });
await orphan.send(`/api/v1/me/tickets/${ticket.id}/messages`, { expected: 404 });
const replacement = browser();
await replacement.send("/login", { method: "POST", body: { email: studentEmail, password } });
await learner.send("/api/v1/me", { expected: 401 });
await replacement.send("/logout", { method: "POST", expected: 204 });
await replacement.send("/api/v1/me", { expected: 401 });
console.log("PASS ticket isolation, single active session, and logout");
