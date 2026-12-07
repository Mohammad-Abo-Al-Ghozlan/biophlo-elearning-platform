import { useState } from "react";
import { Link } from "react-router-dom";
import { ApiError, apiAsset, apiData, apiRequest, field, signedDownload } from "../../lib/api";
import { contentPath } from "../../lib/siteContent";
import type { PageDefinition } from "../../types";
import { ActionForm, ConnectedHeading, Data, Panel, Rows } from "./ConnectedUi";

export type CourseOutline = { id: string; title: string; lessons: { id: string; title: string; type: string; duration_seconds: number | null }[] }[];
type Course = { id: string; slug: string; title: string; short_description?: string; description?: string; lesson_count: number; preview_available: boolean; cover_image_url?: string; modules?: CourseOutline };
type MediaFile = { label: string; kind: string; download_path: string };
type LibraryItem = { id: string; slug: string; title: string; summary?: string; body?: string; type?: string; file?: MediaFile | null; available_files?: MediaFile[] };
type PublicEntry = { id: string; title: string; answer?: string; description?: string; transcript?: string; youtube_id?: string };
type ContentPage = { title: string; blocks: { type: string; payload: Record<string, unknown> }[] };

export function SignedFile({ path, label }: { path: string; label: string }) {
  const [download, setDownload] = useState<string>();
  return <>
    <ActionForm label={label} onSubmit={async () => {
      const response = await apiData<{ url: string }>(path);
      const url = signedDownload(response.url);
      if (!url) throw new ApiError(0, "The server returned an invalid download link.");
      setDownload(url);
    }} />
    {download && <p><a href={download}>Download PDF</a> · The link expires shortly.</p>}
  </>;
}

export function Outline({ modules }: { modules: CourseOutline }) {
  if (modules.length === 0) return <p>No lessons are published yet.</p>;
  return <div className="connected-stack">{modules.map((module) => <details key={module.id} open>
    <summary>{module.title}</summary>
    <ul>{module.lessons.map((lesson) => <li key={lesson.id}>{lesson.title} <small>· {lesson.type}</small></li>)}</ul>
  </details>)}</div>;
}

function Catalog() {
  const [query, setQuery] = useState("");
  return <>
    <ActionForm label="Search catalog" onSubmit={async (values) => setQuery(field(values, "q"))}><label>Search by course title<input name="q" type="search" maxLength={120} /></label></ActionForm>
    <Rows<Course> path={`/api/v1/courses?sort=newest${query ? `&q=${encodeURIComponent(query)}` : ""}`} empty="No published courses match that search.">
      {(courses) => <div className="connected-grid">{courses.map((course) => <Panel key={course.id} heading={course.title}>
        {apiAsset(course.cover_image_url) && <img className="connected-cover" src={apiAsset(course.cover_image_url)} alt="" />}
        <p>{course.short_description}</p><small>{course.lesson_count} lessons</small><Link to={`/courses/${course.slug}`}>View course</Link>
      </Panel>)}</div>}
    </Rows>
  </>;
}

function CourseDetails({ slug }: { slug: string }) {
  return <Data<Course> path={`/api/v1/courses/${slug}`}>{(course) => <>
    <ConnectedHeading title={course.title} detail={course.short_description} />
    <Panel heading="Course overview"><p>{course.description}</p><Link to={`/student/courses/${course.id}`}>Open my course</Link></Panel>
    {course.preview_available && <Panel heading="Free preview"><SignedFile path={`/api/v1/courses/${slug}/preview`} label="Request the lesson preview" /></Panel>}
    <Panel heading="Outline"><Outline modules={course.modules ?? []} /></Panel>
  </>}</Data>;
}

function Library({ path, detail }: { path: "resources" | "past-papers"; detail?: string }) {
  const [query, setQuery] = useState("");
  function fileActions(record: LibraryItem) {
    const files = record.available_files ?? (record.file ? [record.file] : []);
    return files.map((file) => <SignedFile key={file.kind} path={apiAsset(file.download_path) ?? ""} label={file.label} />);
  }
  if (detail) return <Data<LibraryItem> path={`/api/v1/${path}/${detail}`}>{(record) => <Panel heading={record.title}>
    <p>{record.summary}</p><p className="connected-text">{record.body}</p>{fileActions(record)}
    <ActionForm label="Save to my library" success="Saved." onSubmit={() => apiRequest(`/api/v1/me/saved/${path}/${record.id}`, { method: "PUT" })} />
  </Panel>}</Data>;

  return <>
    <ActionForm label="Search library" onSubmit={async (values) => setQuery(field(values, "q"))}><label>Search materials<input name="q" type="search" maxLength={120} /></label></ActionForm>
    <Rows<LibraryItem> path={`/api/v1/${path}${query ? `?q=${encodeURIComponent(query)}` : ""}`}>
      {(items) => <div className="connected-grid">{items.map((record) => <Panel key={record.id} heading={record.title}>
        <p>{record.summary}</p>{path === "resources" ? <Link to={`/resources/${record.slug}`}>View resource</Link> : fileActions(record)}
      </Panel>)}</div>}
    </Rows>
  </>;
}

export function ContentBlocks({ content }: { content: ContentPage }) {
  return <div className="connected-stack">{content.blocks.map(({ payload, type }, index) => {
    const heading = typeof payload.heading === "string" ? payload.heading : typeof payload.name === "string" ? payload.name : content.title;
    const text = ["role", "body", "summary", "bio"].flatMap((key) => typeof payload[key] === "string" ? [payload[key]] : []);
    const cta = payload.cta as { label?: unknown; target_path?: unknown } | undefined;
    const ctaPath = contentPath(cta?.target_path);
    return <Panel key={`${type}-${index}`} heading={heading}>
      {text.map((item, n) => <p className="connected-text" key={n}>{item}</p>)}
      {ctaPath && typeof cta?.label === "string" && <Link to={ctaPath}>{cta.label}</Link>}
    </Panel>;
  })}</div>;
}

function PublicVideo({ entry }: { entry: PublicEntry }) {
  const [show, setShow] = useState(false);
  const id = entry.youtube_id && /^[A-Za-z0-9_-]{11}$/.test(entry.youtube_id) ? entry.youtube_id : undefined;
  return <Panel heading={entry.title}>
    <p>{entry.description}</p>
    {id && (show ? <iframe className="connected-video" title={entry.title} src={`https://www.youtube-nocookie.com/embed/${id}`} allow="fullscreen" allowFullScreen /> :
      <button type="button" onClick={() => setShow(true)}>Load YouTube video</button>)}
    {entry.transcript && <details><summary>Transcript</summary><p className="connected-text">{entry.transcript}</p></details>}
  </Panel>;
}

export function ConnectedPublic({ page, keyPart }: { page: PageDefinition; keyPart?: string }) {
  if (page.id === "course-details" && keyPart) return <CourseDetails slug={keyPart} />;
  if (page.id === "course-catalog") return <><ConnectedHeading title="Course Catalog" /><Catalog /></>;
  if (page.id === "resources" || page.id === "resource-details" || page.id === "past-papers") return <><ConnectedHeading title={page.title} /><Library path={page.id === "past-papers" ? "past-papers" : "resources"} detail={keyPart} /></>;
  if (page.id === "videos" || page.id === "faq") return <>
    <ConnectedHeading title={page.title} />
    <Rows<PublicEntry> path={`/api/v1/${page.id === "videos" ? "videos" : "faqs"}`}>
      {(entries) => <div className="connected-stack">{entries.map((entry) => page.id === "videos" ? <PublicVideo key={entry.id} entry={entry} /> :
        <Panel key={entry.id} heading={entry.title}><p className="connected-text">{entry.answer}</p></Panel>)}</div>}
    </Rows>
  </>;
  if (page.id === "contact") return <><ConnectedHeading title="Contact us" /><Panel heading="Send an inquiry">
    <ActionForm label="Send message" success="Inquiry received." onSubmit={(values) => apiRequest("/api/v1/contact-inquiries", { method: "POST",
      body: { kind: "contact", name: field(values, "name"), email: field(values, "email"), message: field(values, "message"), consent: values.has("consent") } })}>
      <label>Name<input name="name" required maxLength={120} /></label>
      <label>Email<input name="email" type="email" required maxLength={254} /></label>
      <label>Message<textarea name="message" required maxLength={4000} /></label>
      <label className="connected-check"><input type="checkbox" name="consent" required /> I agree to be contacted about this inquiry.</label>
    </ActionForm>
  </Panel></>;
  if (["home", "about", "instructor", "terms", "privacy", "cookies", "accessibility"].includes(page.id)) return <>
    <ConnectedHeading title={page.id === "home" ? "Learn biology with BIOPHLO" : page.title} />
    <Data<ContentPage> path={`/api/v1/pages/${page.id}`}>{(content) => <ContentBlocks content={content} />}</Data>
    {page.id === "home" && <><h2>Published courses</h2><Catalog /></>}
  </>;
  if (page.id === "support") return <><ConnectedHeading title="Support" /><div className="connected-actions"><Link to="/student/support">Open a support ticket</Link><Link to="/faq">Read FAQs</Link><Link to="/contact">Contact BIOPHLO</Link></div></>;
  if (["subjects", "curricula", "grades"].includes(page.id)) return <>
    <ConnectedHeading title={page.title} />
    <Rows<{ id: string; name: string }> path={`/api/v1/taxonomies?type=${page.id}`}>{(items) => <ul>{items.map((item) => <li key={item.id}>{item.name}</li>)}</ul>}</Rows>
  </>;
  return null;
}
