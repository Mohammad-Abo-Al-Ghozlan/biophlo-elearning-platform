import { useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { ApiError, apiData, apiRequest, field, uploadMedia, when } from "../../lib/api";
import { Outline, type CourseOutline } from "./ConnectedPublic";
import { ActionForm, Data, Panel, Rows } from "./ConnectedUi";

type AdminCourse = { id: string; title: string; slug: string; locale: string; status: string; short_description: string | null; visibility: string };
type Module = { id: string; title: string; lessons?: { id: string; title: string }[] };
type Release = { id: string; version: number; published_at: string };
type Grant = { id: string; course_id: string; learner_id: string; starts_at: string; ends_at: string | null; revoked_at: string | null };
type Package = { id: string; course_id: string; standard: string; state: string; failure_code: string | null };

export function AdminCourses() {
  return <><Link to="/admin/courses/new">Create course</Link>
    <Rows<AdminCourse> path="/api/v1/admin/courses">{(rows) => <ul className="connected-stack">{rows.map((course) =>
      <li key={course.id}><Link to={`/admin/courses/${course.id}`}>{course.title}</Link> · {course.status} · {course.visibility}</li>)}</ul>}</Rows>
  </>;
}

function CourseForm({ course, onSaved }: { course?: AdminCourse; onSaved: (id: string) => void }) {
  return <ActionForm label={course ? "Save course details" : "Create draft course"} success="Course saved." onSubmit={async (values) => {
    const saved = await apiData<AdminCourse>(course ? `/api/v1/admin/courses/${course.id}` : "/api/v1/admin/courses", {
      method: course ? "PATCH" : "POST", body: { title: field(values, "title"), slug: field(values, "slug"), short_description: field(values, "summary"),
        visibility: field(values, "visibility"), locale: field(values, "locale") },
    });
    onSaved(saved.id);
  }}>
    <label>Title<input name="title" maxLength={160} defaultValue={course?.title} required /></label>
    <label>Slug<input name="slug" pattern="[a-z0-9]+(-[a-z0-9]+)*" maxLength={64} defaultValue={course?.slug} required /></label>
    <label>Summary<textarea name="summary" maxLength={500} defaultValue={course?.short_description ?? ""} required /></label>
    <label>Language<select name="locale" defaultValue={course?.locale ?? "en"}><option value="en">English</option><option value="ar">Arabic</option></select></label>
    <label>Visibility<select name="visibility" defaultValue={course?.visibility ?? "private"}><option value="private">Private</option><option value="unlisted">Unlisted</option><option value="public">Public</option></select></label>
  </ActionForm>;
}

function Modules({ id }: { id: string }) {
  const [update, setUpdate] = useState(0);
  return <>
    <ActionForm label="Add module" success="Module created." onSubmit={async (values) => {
      await apiRequest(`/api/v1/admin/courses/${id}/modules`, { method: "POST", body: { title: field(values, "title") } });
      setUpdate((revision) => revision + 1);
    }}><label>Module title<input name="title" maxLength={160} required /></label></ActionForm>
    <Data<{ modules: Module[] }> key={update} path={`/api/v1/admin/courses/${id}/outline`}>{({ modules }) =>
      modules.length === 0 ? <p>Add a module and lesson before publishing.</p> : <div className="connected-stack">{modules.map((module) =>
        <Panel heading={module.title} key={module.id}>
          <ul>{module.lessons?.map((lesson) => <li key={lesson.id}>{lesson.title}</li>)}</ul>
          <ActionForm label="Add lesson" onSubmit={async (values) => {
            await apiRequest(`/api/v1/admin/modules/${module.id}/lessons`, { method: "POST",
              body: { title: field(values, "title"), type: field(values, "type"), preview_enabled: values.has("preview") } });
            setUpdate((revision) => revision + 1);
          }}>
            <label>Lesson title<input name="title" maxLength={160} required /></label>
            <label>Type<select name="type"><option value="article">Article</option><option value="video">Video</option><option value="quiz">Quiz</option><option value="assignment">Assignment</option></select></label>
            <label className="connected-check"><input type="checkbox" name="preview" /> Mark as preview lesson</label>
          </ActionForm>
        </Panel>)}</div>
    }</Data>
  </>;
}

export function CourseEditor({ id }: { id?: string }) {
  const navigate = useNavigate();
  if (!id) return <Panel heading="Draft course"><CourseForm onSaved={(id) => navigate(`/admin/courses/${id}`, { replace: true })} /></Panel>;
  return <Data<AdminCourse> path={`/api/v1/admin/courses/${id}`}>{(course, refresh) => <>
    <Panel heading="Course metadata"><CourseForm course={course} onSaved={() => refresh()} /></Panel>
    <Panel heading="Curriculum"><Modules id={id} /></Panel>
    <Link to={`/admin/courses/${id}/preview`}>Open draft outline preview</Link>
    <Panel heading={`Release · ${course.status}`}>
      <ActionForm label="Apply publication transition" onSubmit={async (values) => {
        await apiRequest(`/api/v1/admin/courses/${id}/publish`, { method: "POST", body: { action: field(values, "action") } });
        refresh();
      }}><label>Action<select name="action"><option value="publish">Publish</option><option value="draft">Return to draft</option><option value="review">Send for review</option><option value="archive">Archive</option></select></label></ActionForm>
      {course.status === "published" && <><Link to={`/courses/${course.slug}`}>Open public course</Link>
        <Rows<Release> path={`/api/v1/admin/courses/${id}/versions`}>{(records) => <ul>{records.map((release) => <li key={release.id}>Version {release.version} · <code>{release.id}</code></li>)}</ul>}</Rows>
        <ActionForm label="Set preview PDF" success="Preview updated." onSubmit={(values) => apiRequest(`/api/v1/admin/courses/${id}/preview`, {
          method: "PUT", body: { media_id: field(values, "media_id").trim() || null },
        })}><label>Scanned preview media UUID (blank removes preview)<input name="media_id" maxLength={36} /></label></ActionForm>
      </>}
    </Panel>
  </>}</Data>;
}

export function AdminCoursePreview({ id }: { id: string }) {
  return <Data<AdminCourse> path={`/api/v1/admin/courses/${id}`}>{(course) => <Panel heading={course.title}>
    <p>{course.short_description}</p><p>This is a draft outline preview. It does not launch SCORM or grant learner access.</p>
    <Data<{ modules: CourseOutline }> path={`/api/v1/admin/courses/${id}/outline`}>{(outline) => <Outline modules={outline.modules} />}</Data>
    <Link to={`/admin/courses/${id}`}>Return to editor</Link>
  </Panel>}</Data>;
}

export function Enrollments() {
  const [version, setVersion] = useState(0);
  return <>
    <Panel heading="Grant course access"><ActionForm idempotent label="Grant access" success="Access grant recorded." onSubmit={async (values) => {
      await apiRequest("/api/v1/admin/enrollments", { method: "POST", body: {
        course_id: field(values, "course"), learner_id: field(values, "learner"), reason: field(values, "reason"), request_id: field(values, "_operation"),
      } });
      setVersion((n) => n + 1);
    }}>
      <label>Course UUID<input name="course" maxLength={36} required /></label>
      <label>Learner UUID<input name="learner" maxLength={36} required /></label>
      <label>Reason<select name="reason"><option value="staff_approval">Staff approval</option><option value="school_enrollment">School enrollment</option><option value="support">Support</option><option value="scholarship">Scholarship</option></select></label>
    </ActionForm></Panel>
    <Rows<Grant> key={version} path="/api/v1/admin/enrollments">{(grants, refresh) => <div className="connected-grid">{grants.map((grant) =>
      <Panel heading={grant.revoked_at ? "Revoked grant" : "Recorded grant"} key={grant.id}><p>Learner {grant.learner_id}</p><p>Course {grant.course_id}</p>
        <small>Starts {when(grant.starts_at)} · Ends {when(grant.ends_at)}</small>
        {!grant.revoked_at && <ActionForm label="Revoke grant" onSubmit={async () => {
          await apiRequest(`/api/v1/admin/enrollments/${grant.id}/revoke`, { method: "POST", body: { reason: "correction" } }); refresh();
        }}><label className="connected-check"><input type="checkbox" required /> Confirm revocation of this learner’s grant.</label></ActionForm>}
      </Panel>)}</div>}</Rows>
  </>;
}

export function Packages({ upload }: { upload?: boolean }) {
  const navigate = useNavigate();
  if (upload) return <Panel heading="Quarantine a SCORM package">
    <ActionForm label="Queue package import" onSubmit={async (values) => {
      const file = values.get("file");
      if (!(file instanceof File) || file.size === 0) throw new ApiError(422, "Choose an approved SCORM ZIP.");
      const body = new FormData();
      body.set("course_id", field(values, "course_id"));
      body.set("file", file);
      await apiRequest("/api/v1/admin/packages", { method: "POST", body });
      navigate("/admin/articulate");
    }}>
      <label>Course UUID<input name="course_id" maxLength={36} required /></label><label>Package ZIP<input type="file" name="file" accept=".zip,application/zip" required /></label>
    </ActionForm>
    <p>Uploads remain quarantined until scanned and imported. Never upload real course content to a sandbox without approval.</p>
  </Panel>;
  return <>
    <div className="connected-actions"><Link to="/admin/articulate/upload">Queue a package</Link><Link to="/admin/settings/scorm">Runtime diagnostics</Link></div>
    <Rows<Package> path="/api/v1/admin/packages">{(items, refresh) => <div className="connected-grid">{items.map((item) => <Panel heading={`${item.standard} · ${item.state}`} key={item.id}>
      <small>Course {item.course_id}</small>{item.failure_code && <p>{item.failure_code}</p>}
      {item.state === "ready" && <ActionForm label="Select for course release" success="Package selected." onSubmit={async (values) => {
        await apiRequest(`/api/v1/admin/packages/${item.id}/publish`, { method: "POST", body: { release_id: field(values, "release_id") } });
      }}><label>Current release UUID<input name="release_id" required maxLength={36} /></label></ActionForm>}
      {item.failure_code === "import_unavailable" && <ActionForm label="Retry import" onSubmit={async () => {
        await apiRequest(`/api/v1/admin/packages/${item.id}/retry`, { method: "POST" }); refresh();
      }} />}
    </Panel>)}</div>}</Rows>
  </>;
}

export function ArtworkUpload({ purpose = "badge_artwork", onUpload }: { purpose?: "badge_artwork" | "public_image" | "private_document" | "support_document"; onUpload?: (id: string) => void }) {
  const [result, setResult] = useState<{ id: string; status: string }>();
  return <>
    <ActionForm label="Upload for scanning" onSubmit={async (values) => {
      const file = values.get("asset");
      if (!(file instanceof File)) throw new ApiError(422, "Choose a file.");
      const status = await uploadMedia(file, purpose);
      setResult(status);
      if (status.status === "ready") onUpload?.(status.id);
    }}><label>File<input name="asset" type="file" accept={purpose.endsWith("_document") ? "application/pdf" : "image/png,image/jpeg,image/webp"} required /></label></ActionForm>
    {result && <p role="status">{result.status === "ready" ? "Approved media" : "Quarantined media"} UUID: <code>{result.id}</code></p>}
  </>;
}
