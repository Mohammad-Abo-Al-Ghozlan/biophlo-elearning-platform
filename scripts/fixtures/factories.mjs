import { createHash } from "node:crypto";

const namespace = Buffer.from("267d3b2d1f32458b84529d44bca50973", "hex");
const createdAt = "2026-01-01T00:00:00.000Z";

function fixtureId(kind, key) {
  const bytes = createHash("sha1")
    .update(namespace)
    .update(`${kind}:${key}`, "utf8")
    .digest()
    .subarray(0, 16);

  bytes[6] = (bytes[6] & 0x0f) | 0x50;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = bytes.toString("hex");
  return [
    hex.slice(0, 8),
    hex.slice(8, 12),
    hex.slice(12, 16),
    hex.slice(16, 20),
    hex.slice(20),
  ].join("-");
}

export function makeUser(key, { displayName, role = "learner", status = "active", verified = true }) {
  return {
    id: fixtureId("user", key),
    display_name: displayName,
    email: `${key}@biophlo.example.test`,
    role,
    status,
    email_verified_at: verified ? createdAt : null,
    created_at: createdAt,
  };
}

export function makeCategory(key, { name, sortOrder }) {
  return {
    id: fixtureId("category", key),
    slug: `fixture-${key}`,
    name,
    sort_order: sortOrder,
    created_at: createdAt,
  };
}

export function makeCourse(key, { title, summary, category, instructor, status = "draft", visibility = "private" }) {
  return {
    id: fixtureId("course", key),
    slug: `fixture-${key}`,
    title,
    short_description: summary,
    category_id: category.id,
    instructor_id: instructor.id,
    status,
    visibility,
    created_at: createdAt,
    published_at: status === "published" ? createdAt : null,
  };
}

export function makeCourseModule(key, course, { title, position = 1 }) {
  return {
    id: fixtureId("course-module", `${course.id}:${key}`),
    course_id: course.id,
    title,
    position,
    created_at: createdAt,
  };
}

export function makeCourseLesson(key, module, { title, position = 1, previewEnabled = false }) {
  return {
    id: fixtureId("course-lesson", `${module.id}:${key}`),
    module_id: module.id,
    title,
    type: "article",
    position,
    preview_enabled: previewEnabled,
    created_at: createdAt,
  };
}

export function makeResource(key, { title, summary, category, course, status = "draft", visibility = "private" }) {
  return {
    id: fixtureId("resource", key),
    slug: `fixture-${key}`,
    title,
    summary,
    category_id: category.id,
    course_id: course.id,
    status,
    visibility,
    created_at: createdAt,
    published_at: status === "published" ? createdAt : null,
  };
}

export function makeCohort(key, { name, description }) {
  return {
    id: fixtureId("cohort", key),
    name,
    description,
    created_at: createdAt,
  };
}

export function makeCohortMember(cohort, learner) {
  return {
    id: fixtureId("cohort-member", `${cohort.id}:${learner.id}`),
    cohort_id: cohort.id,
    learner_id: learner.id,
    joined_at: createdAt,
  };
}
