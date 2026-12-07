import { useState } from "react";
import { Link } from "react-router-dom";
import { ApiError, apiData, apiRequest, field, signedDownload, when } from "../../lib/api";
import { ActionForm, Data, Panel, Rows } from "./ConnectedUi";
import { ArtworkUpload } from "./AdminLearning";
import { ThreadPosts } from "./ConnectedStudent";

export type RecordRow = Record<string, unknown>;
export type Column = { key: string; label: string; link?: (row: RecordRow) => string };

function cell(value: unknown) {
  if (value === null || value === undefined) return "—";
  if (typeof value === "boolean") return value ? "Yes" : "No";
  if (typeof value === "number" || typeof value === "string") return String(value);
  if (Array.isArray(value)) return value.filter((item) => typeof item === "string").join(", ");
  return "—";
}

export function RecordTable({ rows, columns }: { rows: RecordRow[]; columns: Column[] }) {
  return <div className="connected-table"><table>
    <thead><tr>{columns.map((col) => <th scope="col" key={col.key}>{col.label}</th>)}</tr></thead>
    <tbody>{rows.map((row, i) => <tr key={String(row.id ?? row.course_id ?? row.day ?? i)}>
      {columns.map((col) => <td key={col.key}>{col.link ? <Link to={col.link(row)}>{cell(row[col.key])}</Link> : cell(row[col.key])}</td>)}
    </tr>)}</tbody>
  </table></div>;
}

export function AdminBadgeActions({ kind }: { kind: "definitions" | "rewards" | "awards" }) {
  const [artwork, setArtwork] = useState("");
  const [revision, setRevision] = useState(0);
  const path = kind === "rewards" ? "reward-rules" : kind === "definitions" ? "badges" : "student-badges";
  return <>
    <Panel heading={kind === "definitions" ? "Create a badge" : kind === "rewards" ? "Create a reward rule" : "Award a manual badge"}>
      {kind === "definitions" && <ArtworkUpload onUpload={setArtwork} />}
      <ActionForm idempotent={kind === "awards"} label={kind === "definitions" ? "Save badge definition" : kind === "rewards" ? "Save reward rule" : "Award badge"} success="Saved." onSubmit={async (values) => {
        let body;
        if (kind === "definitions") {
          const criterion = field(values, "criterion");
          body = {
            name: field(values, "name"), course_id: field(values, "course_id"), image_media_id: field(values, "artwork"), active: values.has("active"),
            criteria: { type: criterion, ...(criterion === "course_completion" ? { min_completion_percent: Number(field(values, "threshold")) } : {}) },
          };
        } else if (kind === "rewards") body = {
          name: field(values, "name"), required_badges: Number(field(values, "threshold")), reward_kind: field(values, "reward_kind"), target_id: field(values, "target"), active: values.has("active"),
        };
        else body = { badge_id: field(values, "badge_id"), learner_id: field(values, "learner_id"), reason: field(values, "reason"), client_request_id: field(values, "_operation") };
        await apiRequest(`/api/v1/admin/${kind === "awards" ? "badge-awards" : path}`, { method: "POST", body });
        setRevision((n) => n + 1);
      }}>
        {kind !== "awards" && <><label>Name<input name="name" maxLength={160} minLength={3} required /></label><label className="connected-check"><input name="active" type="checkbox" /> Active</label></>}
        {kind === "definitions" && <>
          <label>Course UUID<input name="course_id" maxLength={36} required /></label><label>Approved image media UUID<input key={artwork} name="artwork" defaultValue={artwork} maxLength={36} required /></label>
          <label>Criteria<select name="criterion"><option value="manual">Manual</option><option value="course_completion">Verified completion</option></select></label>
          <label>Minimum completion percentage for automatic awards<input name="threshold" type="number" min={1} max={100} defaultValue={100} /></label>
        </>}
        {kind === "rewards" && <>
          <label>Badge threshold<input name="threshold" type="number" min={1} required /></label><label>Reward type<select name="reward_kind"><option value="free_course">Free course</option><option value="bonus_resource">Bonus PDF</option></select></label>
          <label>Published target UUID<input name="target" maxLength={36} required /></label>
        </>}
        {kind === "awards" && <><label>Badge definition UUID<input name="badge_id" maxLength={36} required /></label><label>Learner UUID<input name="learner_id" maxLength={36} required /></label><label>Audit reason<input name="reason" maxLength={500} required /></label></>}
      </ActionForm>
    </Panel>
    <Rows<RecordRow> key={revision} path={`/api/v1/admin/${path}`}>
      {(rows) => <RecordTable rows={rows} columns={[{ key: "id", label: "ID" }, { key: "name", label: "Name" }, ...(kind === "awards" ? [{ key: "learner_id", label: "Learner" }, { key: "revoked_at", label: "Revoked" }] : [{ key: "active", label: "Active" }])]} />}
    </Rows>
  </>;
}

const reportTypes = ["acquisition", "enrollment", "completion", "engagement", "course-performance"];

export function Reports({ type }: { type: string }) {
  const [filters, setFilters] = useState("");
  return <>
    <ActionForm label="Apply date range" onSubmit={async (data) => {
      const chosen = new URLSearchParams();
      for (const key of ["from", "to"]) if (field(data, key)) chosen.set(key, field(data, key));
      setFilters(chosen.toString());
    }}><label>From (UTC)<input type="date" name="from" /></label><label>To (UTC)<input type="date" name="to" /></label></ActionForm>
    <Rows<RecordRow> path={`/api/v1/admin/reports/${type}${filters ? `?${filters}` : ""}`} empty="No records for this date range.">
      {(rows) => <RecordTable rows={rows} columns={type === "course-performance" ? [{ key: "title", label: "Course" }, { key: "enrollments", label: "Enrollments" }, { key: "completions", label: "Completions" }, { key: "engaged_enrollments", label: "Engaged learners" }] :
        [{ key: "day", label: "UTC date" }, { key: "total", label: "Total" }]} />}
    </Rows>
  </>;
}

export function Exports() {
  const [version, setVersion] = useState(0);
  return <>
    <Panel heading="Create CSV export">
      <ActionForm idempotent label="Queue export" success="Export queued. Refresh the history after the worker runs." onSubmit={async (values) => {
        await apiRequest("/api/v1/admin/exports", { method: "POST", body: { report_type: field(values, "type"), request_id: field(values, "_operation") } });
        setVersion((n) => n + 1);
      }}>
        <label>Report<select name="type">{reportTypes.map((type) => <option key={type} value={type}>{type}</option>)}</select></label>
      </ActionForm>
    </Panel>
    <button type="button" onClick={() => setVersion((n) => n + 1)}>Refresh export history</button>
    <Rows<{ id: string; report_type: string; state: string; row_count: number | null; download_url: string | null; failure_code: string | null }> key={version} path="/api/v1/admin/exports">
      {(rows) => <ul>{rows.map((record) => <li key={record.id}>{record.report_type} · {record.state} {record.row_count !== null && `· ${record.row_count} rows`} {record.failure_code && `· ${record.failure_code}`}
        {signedDownload(record.download_url) && <> · <a href={signedDownload(record.download_url)}>Download CSV</a></>}</li>)}</ul>}
    </Rows>
  </>;
}

export function SupportOps({ actorId }: { actorId: string }) {
  const [active, setActive] = useState<{ id: string; state: string }>();
  return <>
    <Rows<{ id: string; state: string; assignee_id: string | null; updated_at: string }> path="/api/v1/admin/tickets">
      {(rows, refresh) => <div className="connected-grid">{rows.map((row) => <Panel heading={row.state === "closed" ? "Closed ticket" : "Open ticket"} key={row.id}>
        <p>{row.id} · {when(row.updated_at)}</p>
        <button type="button" onClick={() => setActive(row)}>Open messages</button>
        {!row.assignee_id && <ActionForm label="Assign to me" onSubmit={async () => {
          const result = await apiData<{ id: string; state: string }>(`/api/v1/admin/tickets/${row.id}`, { method: "PATCH", body: { assignee_id: actorId } });
          setActive(result); refresh();
        }} />}
        {row.assignee_id === actorId && <ActionForm label={row.state === "closed" ? "Reopen" : "Close"} onSubmit={async () => {
          const result = await apiData<{ id: string; state: string }>(`/api/v1/admin/tickets/${row.id}`, { method: "PATCH", body: { state: row.state === "closed" ? "open" : "closed" } });
          setActive(result); refresh();
        }} />}
      </Panel>)}</div>}
    </Rows>
    {active && <Panel heading="Support conversation"><ThreadPosts key={active.id} path={`/api/v1/admin/tickets/${active.id}/messages`} channel="messages" open={active.state === "open"} ticket /></Panel>}
  </>;
}

type Settings = { site_name?: string | null; contact_email?: string | null; contact_phone?: string | null; canonical_url?: string | null; meta_title?: string | null; meta_description?: string | null; logo_media_id?: string | null; favicon_media_id?: string | null; timezone?: string; maintenance?: boolean; maintenance_message?: string | null; enabled_locales?: string[] };

export function SiteSettings({ general = false }: { general?: boolean }) {
  const path = `/api/v1/admin/settings/${general ? "general" : "site"}`;
  const keys = ["site_name", "contact_email", "contact_phone", "canonical_url", "meta_title", "meta_description", "logo_media_id", "favicon_media_id"] as const;
  return <Data<Settings> path={path}>{(settings) => <Panel heading={general ? "General settings" : "Brand, contact and SEO"}>
    {!general && <ArtworkUpload purpose="public_image" />}
    <ActionForm label="Save settings" success="Settings saved." onSubmit={(values) => apiRequest(path, {
      method: "PATCH", body: general ? {
        timezone: field(values, "timezone"), enabled_locales: values.has("arabic") ? ["en", "ar"] : ["en"],
        maintenance: values.has("maintenance"), maintenance_message: field(values, "message") || null,
      } : Object.fromEntries(keys.map((key) => [key, field(values, key) || null])),
    })}>
      {general ? <>
        <label>Timezone<input name="timezone" defaultValue={settings.timezone} required /></label>
        <label className="connected-check"><input type="checkbox" name="arabic" defaultChecked={settings.enabled_locales?.includes("ar")} /> Enable Arabic</label>
        <label className="connected-check"><input type="checkbox" name="maintenance" defaultChecked={settings.maintenance} /> Publish maintenance notice</label>
        <label>Maintenance message<input name="message" maxLength={240} defaultValue={settings.maintenance_message ?? ""} /></label>
      </> : keys.map((key) => <label key={key}>{key.replaceAll("_", " ")}<input name={key} defaultValue={settings[key] ?? ""} /></label>)}
    </ActionForm>
  </Panel>}</Data>;
}

type DraftInventory = { pages: { slug: string; kind: string; version: number; published_version: number | null }[]; menus: { key: string; version: number; published_version: number | null }[] };

function starterPage(slug: string, legal: boolean) {
  const text = "Write the draft content here.";
  const block = slug === "home" ? { type: "hero", payload: { heading: "Learn biology with BIOPHLO", summary: text } } :
    slug === "instructor" ? { type: "profile", payload: { name: "Dr. Ola", role: "Instructor", bio: text } } :
      { type: legal ? "legal_section" : "section", payload: { heading: "BIOPHLO", body: text } };
  return { title: "BIOPHLO", blocks: [block], ...(legal ? { effective_on: new Date().toISOString().slice(0, 10) } : {}) };
}

function JsonDraftForm({ path, version, draft, refresh }: { path: string; version: number; draft: object; refresh: () => void }) {
  return <ActionForm label="Save JSON draft" onSubmit={async (values) => {
    let data;
    try { data = JSON.parse(field(values, "draft")); }
    catch { throw new ApiError(422, "Enter valid JSON."); }
    if (!data || typeof data !== "object" || Array.isArray(data)) throw new ApiError(422, "The draft must be a JSON object.");
    await apiRequest(path, { method: "PUT", body: { ...data, version } });
    refresh();
  }}><label>Structured draft<textarea rows={12} name="draft" defaultValue={JSON.stringify(draft, null, 2)} required /></label></ActionForm>;
}

function PublishDraft({ path, version, refresh }: { path: string; version: number; refresh: () => void }) {
  return <ActionForm label="Publish saved version" onSubmit={async () => {
    await apiRequest(`${path}/publish`, { method: "POST", body: { version } }); refresh();
  }}><label className="connected-check"><input type="checkbox" required /> I reviewed the saved draft for publication.</label></ActionForm>;
}

export function ContentEditor({ initial }: { initial: string }) {
  const [slug, setSlug] = useState(initial);
  return <Data<DraftInventory> path="/api/v1/admin/content">
    {(inventory, refresh) => {
      const page = inventory.pages.find((row) => row.slug === slug);
      const path = `/api/v1/admin/content/pages/${slug}`;
      const editor = (draft: object) => <JsonDraftForm key={`${slug}:${page?.version ?? 0}`} path={path} version={page?.version ?? 0} draft={draft} refresh={refresh} />;
      return <>
        <div className="connected-actions">{inventory.pages.map((item) => <button type="button" key={item.slug} onClick={() => setSlug(item.slug)}>{item.slug}</button>)}</div>
        <Panel key={slug} heading={`Draft: ${slug} · version ${page?.version ?? 0}`}>
          {page?.version ? <Data<{ title: string; blocks: unknown[]; effective_on?: string }> key={`${slug}:${page.version}`} path={path}>
            {(draft) => editor({ title: draft.title, blocks: draft.blocks, ...(draft.effective_on ? { effective_on: draft.effective_on } : {}) })}
          </Data> : editor(starterPage(slug, page?.kind === "legal"))}
          {page?.version ? <PublishDraft path={path} version={page.version} refresh={refresh} /> : null}
        </Panel>
      </>;
    }}
  </Data>;
}

export function MenuEditor({ kind }: { kind: "navigation" | "footer" }) {
  return <Data<DraftInventory> path="/api/v1/admin/content">{(inventory, refresh) => {
    const version = inventory.menus.find((item) => item.key === kind)?.version ?? 0;
    const path = `/api/v1/admin/content/menus/${kind}`;
    const firstLink = { label: "Courses", target_path: "/courses" };
    const edit = (draft: object) => <JsonDraftForm key={`${kind}:${version}`} path={path} version={version} draft={draft} refresh={refresh} />;
    return <Panel heading={`${kind === "footer" ? "Footer" : "Navigation"} · draft version ${version}`}>
      {version > 0 ? <Data<{ links?: unknown[]; groups?: unknown[]; copyright?: string | null }> key={version} path={path}>
        {(draft) => edit(kind === "navigation" ? { links: draft.links } : { groups: draft.groups, copyright: draft.copyright })}
      </Data> : edit(kind === "navigation" ? { links: [firstLink] } : { groups: [{ heading: "Explore", links: [firstLink] }] })}
      {version > 0 && <PublishDraft path={path} version={version} refresh={refresh} />}
    </Panel>;
  }}</Data>;
}

export function DataImport() {
  const [job, setJob] = useState<{ id: string; state: string }>();
  const [result, setResult] = useState<unknown>();
  return <>
    <Panel heading="Enrollment import">
      <ActionForm idempotent label="Validate or queue import" onSubmit={async (values) => {
        let rows;
        try { rows = JSON.parse(field(values, "rows")); } catch { throw new ApiError(422, "Enter an array of JSON rows."); }
        if (!Array.isArray(rows)) throw new ApiError(422, "Enter an array of JSON rows.");
        const dry_run = !values.has("apply");
        const response = await apiData<{ id?: string; state?: string; rows?: unknown }>("/api/v1/admin/imports/enrollments", {
          method: "POST", body: { rows, dry_run, ...(dry_run ? {} : { request_id: field(values, "_operation") }) },
        });
        if (response.id && response.state) { setJob({ id: response.id, state: response.state }); setResult(undefined); }
        else { setJob(undefined); setResult(response.rows); }
      }}>
        <label>Rows with course_id and learner_id UUIDs<textarea name="rows" defaultValue="[]" required /></label>
        <label className="connected-check"><input name="apply" type="checkbox" /> Queue actual grants (unchecked runs validation only)</label>
      </ActionForm>
      {result !== undefined && <pre>{JSON.stringify(result, null, 2)}</pre>}
    </Panel>
    {job && <Data<{ state: string; result: unknown }> path={`/api/v1/admin/imports/${job.id}`}>{(info, refresh) => <Panel heading={`Import · ${info.state}`}>
      <p>{job.id}</p><pre>{JSON.stringify(info.result, null, 2)}</pre>
      <button type="button" onClick={refresh}>Refresh import status</button>
    </Panel>}</Data>}
  </>;
}
