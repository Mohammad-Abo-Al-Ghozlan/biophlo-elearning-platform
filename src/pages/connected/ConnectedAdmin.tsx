import { Link } from "react-router-dom";
import { apiRequest, field, type Identity } from "../../lib/api";
import type { PageDefinition } from "../../types";
import { AdminCoursePreview, AdminCourses, ArtworkUpload, CourseEditor, Enrollments, Packages } from "./AdminLearning";
import { AdminBadgeActions, ContentEditor, DataImport, Exports, MenuEditor, RecordTable, Reports, SiteSettings, SupportOps, type Column, type RecordRow } from "./AdminOperations";
import { ActionForm, ConnectedHeading, Data, NotConnected, Panel, Rows } from "./ConnectedUi";

const knownTables: Record<string, { path: string; columns: Column[] }> = {
  users: { path: "users", columns: [{ key: "name", label: "Name", link: (row) => `/admin/users/${row.id}` }, { key: "email", label: "Email" }, { key: "roles", label: "Roles" }, { key: "status", label: "Status" }] },
  students: { path: "students", columns: [{ key: "name", label: "Name", link: (row) => `/admin/users/${row.id}` }, { key: "id", label: "Learner UUID" }, { key: "status", label: "Status" }] },
  instructors: { path: "instructors", columns: [{ key: "name", label: "Name", link: (row) => `/admin/users/${row.id}` }, { key: "id", label: "Instructor UUID" }, { key: "status", label: "Status" }] },
  cohorts: { path: "cohorts", columns: [{ key: "name", label: "Name" }, { key: "status", label: "Status" }] },
  "admin-resources": { path: "resources", columns: [{ key: "title", label: "Title" }, { key: "type", label: "Type" }, { key: "status", label: "Status" }] },
  "admin-past-papers": { path: "past-papers", columns: [{ key: "title", label: "Title" }, { key: "year", label: "Year" }, { key: "status", label: "Status" }] },
  "admin-videos": { path: "videos", columns: [{ key: "title", label: "Title" }, { key: "state", label: "State" }] },
  "admin-faq": { path: "faqs", columns: [{ key: "title", label: "Question" }, { key: "category", label: "Category" }, { key: "state", label: "State" }] },
  testimonials: { path: "testimonials", columns: [{ key: "title", label: "Title" }, { key: "state", label: "State" }] },
  "admin-announcements": { path: "announcements", columns: [{ key: "title", label: "Title" }, { key: "status", label: "Status" }] },
  "contact-inquiries": { path: "contact-inquiries", columns: [{ key: "name", label: "Name" }, { key: "kind", label: "Type" }, { key: "status", label: "Status" }, { key: "created_at", label: "Received" }] },
  "notification-templates": { path: "notification-templates", columns: [{ key: "event_key", label: "Event" }, { key: "locale", label: "Locale" }, { key: "enabled", label: "Enabled" }] },
  "student-progress": { path: "student-progress", columns: [{ key: "learner_id", label: "Learner UUID" }, { key: "title", label: "Course" }, { key: "best_percent", label: "Completion %" }, { key: "best_score", label: "Score" }] },
  "admin-attempts": { path: "attempts", columns: [{ key: "learner_id", label: "Learner UUID" }, { key: "course_id", label: "Course UUID" }, { key: "sequence", label: "Attempt" }, { key: "completion", label: "Completion" }, { key: "score", label: "Score" }] },
  "audit-logs": { path: "security/audit", columns: [{ key: "action", label: "Action" }, { key: "actor_id", label: "Actor UUID" }, { key: "created_at", label: "Time" }] },
  "suspicious-logins": { path: "security/audit?action=session.failed_login", columns: [{ key: "action", label: "Action" }, { key: "created_at", label: "Time" }] },
  localization: { path: "content-translations", columns: [{ key: "key", label: "Key" }, { key: "locale", label: "Locale" }, { key: "approved", label: "Approved" }] },
};

function AccountOperations({ id }: { id: string }) {
  return <Data<RecordRow> path={`/api/v1/admin/users/${id}`}>{(user, refresh) => <>
    <Panel heading={String(user.name ?? "User")}>
      <p>{String(user.email)} · {String(user.status)}</p><p>User UUID: <code>{id}</code></p>
    </Panel>
    <Panel heading="Privileged account changes">
      <p>Reauthenticate with a fresh authenticator code before changing account status.</p>
      <ActionForm label="Reauthenticate" success="Step-up complete." onSubmit={(values) => apiRequest("/api/v1/admin/security/reauthenticate", {
        method: "POST", body: { current_password: field(values, "password"), code: field(values, "code") },
      })}><label>Current password<input name="password" type="password" autoComplete="current-password" required /></label>
        <label>Authenticator code<input name="code" inputMode="numeric" pattern="[0-9]{6}" required /></label>
      </ActionForm>
      <ActionForm label="Change account status" onSubmit={async (values) => {
        await apiRequest(`/api/v1/admin/users/${id}/status`, { method: "PATCH", body: {
          status: field(values, "status"), reason: field(values, "reason"),
        } });
        refresh();
      }}>
        <label>Status<select name="status" defaultValue={String(user.status)}><option value="active">Active</option><option value="suspended">Suspended</option></select></label>
        <label>Reason<select name="reason"><option value="account_support">Account support</option><option value="security">Security</option><option value="policy_violation">Policy violation</option><option value="account_reinstatement">Reinstatement</option></select></label>
      </ActionForm>
    </Panel>
  </>}</Data>;
}

const taxonomies: Record<string, string> = {
  "admin-subjects": "subjects", "admin-curricula": "curricula", "admin-grades": "grades", categories: "categories",
};

export function ConnectedAdmin({ page, keyPart, identity }: { page: PageDefinition; keyPart?: string; identity: Identity }) {
  const table = knownTables[page.id];
  const taxonomy = taxonomies[page.id];
  let body;
  if (table) body = <Rows<RecordRow> path={`/api/v1/admin/${table.path}`}>{(rows) => <RecordTable rows={rows} columns={table.columns} />}</Rows>;
  else if (taxonomy) body = <Rows<RecordRow> path={`/api/v1/admin/taxonomies/${taxonomy}`}>
    {(rows) => <RecordTable rows={rows} columns={[{ key: "name", label: "Name" }, { key: "slug", label: "Slug" }, { key: "is_active", label: "Active" }]} />}
  </Rows>;
  else switch (page.id) {
    case "admin-overview":
      body = <Panel heading="Connected operations"><div className="connected-actions">
        <Link to="/admin/courses">Courses</Link><Link to="/admin/users">Users</Link><Link to="/admin/enrollments">Enrollments</Link>
        <Link to="/admin/articulate">SCORM packages</Link><Link to="/admin/analytics">Reports</Link><Link to="/admin/settings/system-status">Health</Link>
      </div></Panel>;
      break;
    case "user-details": body = keyPart && <AccountOperations id={keyPart} />; break;
    case "admin-courses": body = <AdminCourses />; break;
    case "course-editor": body = <CourseEditor id={keyPart} />; break;
    case "course-preview": body = keyPart && <AdminCoursePreview id={keyPart} />; break;
    case "enrollments": body = <Enrollments />; break;
    case "articulate-packages": body = <Packages />; break;
    case "package-upload": body = <Packages upload />; break;
    case "scorm-settings":
      body = <Data<{ enabled: boolean; packages: Record<string, number>; failed_reconciliations: number }> path="/api/v1/admin/runtime/diagnostics">{(runtime, refresh) => <Panel heading="Runtime status">
        <p>Hosted player {runtime.enabled ? "enabled" : "disabled"} · {runtime.failed_reconciliations} failed reconciliations</p>
        <ul>{Object.entries(runtime.packages).map(([state, count]) => <li key={state}>{state}: {count}</li>)}</ul>
        <button type="button" onClick={refresh}>Refresh</button>
      </Panel>}</Data>;
      break;
    case "admin-achievements": body = <AdminBadgeActions kind="definitions" />; break;
    case "badge-rewards": body = <AdminBadgeActions kind="rewards" />; break;
    case "student-badges": body = <AdminBadgeActions kind="awards" />; break;
    case "website-content":
    case "home-content": body = <ContentEditor initial="home" />; break;
    case "static-pages": body = <ContentEditor initial="about" />; break;
    case "navigation-menus":
    case "header-settings": body = <MenuEditor kind="navigation" />; break;
    case "footer-settings": body = <MenuEditor kind="footer" />; break;
    case "branding":
    case "contact-info":
    case "seo-social": body = <SiteSettings />; break;
    case "general-settings": body = <SiteSettings general />; break;
    case "media-library":
      body = <><Panel heading="Upload public image"><ArtworkUpload purpose="public_image" /></Panel><Panel heading="Upload private PDF"><ArtworkUpload purpose="private_document" /></Panel>
        <Rows<RecordRow> path="/api/v1/admin/media">{(rows) => <RecordTable rows={rows} columns={[{ key: "filename", label: "File" }, { key: "id", label: "Media UUID" }, { key: "status", label: "Status" }]} />}</Rows></>;
      break;
    case "admin-support": body = <SupportOps actorId={identity.id} />; break;
    case "analytics-overview":
    case "course-performance": body = <Reports type="course-performance" />; break;
    case "acquisition-reports": body = <Reports type="acquisition" />; break;
    case "enrollment-reports": body = <Reports type="enrollment" />; break;
    case "completion-reports": body = <Reports type="completion" />; break;
    case "report-export": body = <Exports />; break;
    case "import-export": body = <DataImport />; break;
    case "security-overview": body = <Panel heading="Security review"><Link to="/admin/security/audit-logs">Open audit log</Link><p>Administrative operations are enforced by Laravel permissions and step-up authentication.</p></Panel>; break;
    case "system-status": body = <Data<{ active: boolean; message: string | null }> path="/api/v1/site/maintenance">{(maintenance) => <Panel heading="Public maintenance notice">
      <p>{maintenance.active ? maintenance.message || "Maintenance is active." : "No maintenance notice."}</p><Link to="/admin/settings/general">Edit settings</Link>
    </Panel>}</Data>; break;
    default: body = <NotConnected />;
  }
  return <><ConnectedHeading title={page.id === "admin-overview" ? "Administration" : page.title} />{body || <NotConnected />}</>;
}
