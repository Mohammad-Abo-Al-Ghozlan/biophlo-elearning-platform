import { useRef, useState, type FormEvent, type ReactNode } from "react";
import { Link } from "react-router-dom";
import { useApi } from "../../hooks/useApi";
import { ApiError, requestId, type ApiPage } from "../../lib/api";

export function Failure({ error, retry }: { error: unknown; retry?: () => void }) {
  const issue = error instanceof ApiError ? error : undefined;
  return <div className="connected-message" role="alert">
    <strong>{issue?.status === 401 ? "Sign in to continue" : issue?.status === 403 ? "Access not permitted" : issue?.status === 404 ? "Not found" : "Could not complete the request"}</strong>
    <p>{issue?.message ?? "An unexpected error occurred."}</p>
    {issue?.fields && <ul>{Object.entries(issue.fields).flatMap(([field, messages]) => messages.map((message) => <li key={`${field}:${message}`}>{message}</li>))}</ul>}
    {issue?.requestId && <small>Request ID: {issue.requestId}</small>}
    {issue?.status === 401 ? <Link to="/auth/login">Sign in</Link> : retry && <button type="button" onClick={retry}>Retry</button>}
  </div>;
}

export function Panel({ heading, children }: { heading: string; children: ReactNode }) {
  return <section className="connected-panel"><h2>{heading}</h2>{children}</section>;
}

export function ConnectedHeading({ title, detail }: { title: string; detail?: string }) {
  return <header className="connected-heading"><small>BIOPHLO · Connected workspace</small><h1>{title}</h1>{detail && <p>{detail}</p>}</header>;
}

export function NotConnected() {
  return <div className="connected-message" role="status"><strong>This screen is not connected yet.</strong><p>No demo data or simulated actions are shown in connected mode.</p></div>;
}

export function Data<T>({ path, children }: { path: string; children: (data: T, refresh: () => void) => ReactNode }) {
  const { result, refresh } = useApi<{ data: T }>(path);
  if (result.phase === "loading") return <p role="status">Loading from BIOPHLO…</p>;
  if (result.phase === "error") return <Failure error={result.error} retry={refresh} />;
  return <>{children(result.value.data, refresh)}</>;
}

export function Rows<T>({ path, empty = "Nothing to show yet.", children }: { path: string; empty?: string; children: (rows: T[], refresh: () => void) => ReactNode }) {
  const [paging, setPaging] = useState({ source: path, page: 1 });
  const page = paging.source === path ? paging.page : 1;
  const { result, refresh } = useApi<ApiPage<T>>(`${path}${path.includes("?") ? "&" : "?"}per_page=20&page=${page}`);
  if (result.phase === "loading") return <p role="status">Loading from BIOPHLO…</p>;
  if (result.phase === "error") return <Failure error={result.error} retry={refresh} />;
  const { data, meta } = result.value;
  const more = meta.page * meta.per_page < meta.total;
  return <>
    {data.length > 0 ? children(data, refresh) : <p role="status">{empty}</p>}
    {(page > 1 || more) && <nav className="connected-actions" aria-label="Results pages">
      <button type="button" disabled={page <= 1} onClick={() => setPaging({ source: path, page: page - 1 })}>Previous</button>
      <span>Page {page} · {meta.total} results</span>
      <button type="button" disabled={!more} onClick={() => setPaging({ source: path, page: page + 1 })}>Next</button>
    </nav>}
  </>;
}

export function ActionForm({ children, label, onSubmit, success, idempotent = false }: {
  children?: ReactNode; label: string; onSubmit: (data: FormData) => Promise<unknown>; success?: string; idempotent?: boolean;
}) {
  const [pending, setPending] = useState(false);
  const [issue, setIssue] = useState<unknown>();
  const [saved, setSaved] = useState(false);
  const submission = useRef<{ id: string; signature: string } | null>(null);
  const submitting = useRef(false);
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (submitting.current) return;
    const fields = new FormData(event.currentTarget);
    submitting.current = true;
    setPending(true);
    setIssue(undefined);
    setSaved(false);
    try {
      if (idempotent) {
        const entries = JSON.stringify(Array.from(fields, ([key, value]) => [key, typeof value === "string" ? value : [value.name, value.size, value.lastModified]]));
        const digest = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(entries));
        const signature = new Uint8Array(digest).join(",");
        if (submission.current?.signature !== signature) submission.current = { id: requestId(), signature };
        fields.set("_operation", submission.current.id);
      }
      await onSubmit(fields);
      submission.current = null;
      setSaved(true);
    } catch (error) {
      setIssue(error);
    } finally {
      submitting.current = false;
      setPending(false);
    }
  }
  return <form className="connected-form" onSubmit={(event) => void submit(event)}>
    {children}
    {issue !== undefined && <Failure error={issue} />}
    {saved && success && <p role="status">{success}</p>}
    <div className="connected-actions"><button className="button button--orange" disabled={pending}>{pending ? "Working…" : label}</button></div>
  </form>;
}
