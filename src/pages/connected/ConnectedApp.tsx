import { useEffect, useState } from "react";
import { Link, Navigate, useNavigate } from "react-router-dom";
import { PublicShell } from "../../components/public/PublicShell";
import { findPageByPath, pageInventory } from "../../data/pageInventory";
import { useApi } from "../../hooks/useApi";
import { ApiError, apiRequest, isStaff, routeKey, type Identity } from "../../lib/api";
import { brandImage, type PublishedSite } from "../../lib/siteContent";
import type { PageDefinition } from "../../types";
import { AdminShell } from "../admin/AdminShell";
import { StudentLayout } from "../student/StudentLayout";
import { ConnectedAdmin } from "./ConnectedAdmin";
import { ConnectedAuth } from "./ConnectedAuth";
import { ConnectedPublic } from "./ConnectedPublic";
import { ConnectedStudent } from "./ConnectedStudent";
import { ConnectedHeading, Failure, NotConnected } from "./ConnectedUi";
import "../../styles/connected.css";

const patterns: readonly [RegExp, string][] = [
  [/^\/courses\/([^/]+)$/, "course-details"],
  [/^\/resources\/([^/]+)$/, "resource-details"],
  [/^\/student\/courses\/([^/]+)\/modules$/, "course-modules"],
  [/^\/student\/courses\/([^/]+)$/, "student-course-details"],
  [/^\/student\/learn\/([^/]+)$/, "course-player"],
  [/^\/student\/certificates\/([^/]+)$/, "badge-details"],
  [/^\/student\/support\/([^/]+)$/, "support-request-details"],
  [/^\/admin\/users\/([^/]+)$/, "user-details"],
  [/^\/admin\/courses\/([^/]+)\/preview$/, "course-preview"],
  [/^\/admin\/courses\/([^/]+)$/, "course-editor"],
];

function resolve(pathname: string) {
  const exact = findPageByPath(pathname);
  if (pathname === "/admin/courses/new" && exact) return { page: exact, keyPart: undefined };
  for (const [pattern, id] of patterns) {
    const match = pattern.exec(pathname);
    if (!match || (exact && exact.id !== id && !exact.id.startsWith("rise-"))) continue;
    const keyPart = routeKey(match[1]);
    const definition = pageInventory.find((item) => item.id === id);
    if (keyPart && definition) return { page: { ...definition, path: pathname }, keyPart };
  }
  return { page: exact ?? findPageByPath("/404")!, keyPart: undefined };
}

function SessionWorkspace({ page, keyPart }: { page: PageDefinition; keyPart?: string }) {
  const session = useApi<{ data: Identity }>("/api/v1/me");
  const navigate = useNavigate();
  const [logoutError, setLogoutError] = useState<unknown>();
  const [leaving, setLeaving] = useState(false);
  async function logout() {
    if (leaving) return;
    setLeaving(true);
    setLogoutError(undefined);
    try {
      await apiRequest("/logout", { method: "POST" });
      navigate("/auth/login", { replace: true });
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) navigate("/auth/login", { replace: true });
      else setLogoutError(error);
    } finally {
      setLeaving(false);
    }
  }
  if (session.result.phase === "loading") return <div className="connected-app"><p role="status">Checking your BIOPHLO session…</p></div>;
  if (session.result.phase === "error") {
    if (session.result.error instanceof ApiError && session.result.error.status === 401) return <Navigate to="/auth/login" replace />;
    if (session.result.error instanceof ApiError && session.result.error.status === 403 && /verifi/i.test(session.result.error.message)) return <Navigate to="/auth/verify-email" replace />;
    return <div className="connected-app"><Failure error={session.result.error} retry={session.refresh} /></div>;
  }
  const identity = session.result.value.data;
  if (page.area === "admin" && !isStaff(identity)) {
    return <div className="connected-app"><ConnectedHeading title="Access denied" detail="A staff account is required." /><Link to="/student">Back to student dashboard</Link></div>;
  }
  const note = logoutError !== undefined && <Failure error={logoutError} />;
  if (page.area === "admin") return <AdminShell page={page} identity={identity} onSignOut={() => void logout()} signingOut={leaving}>
    <div className="connected-app">{note}<ConnectedAdmin page={page} keyPart={keyPart} identity={identity} /></div>
  </AdminShell>;
  return <StudentLayout page={page} identity={identity} onSignOut={() => void logout()} signingOut={leaving}>
    <div className="connected-app">{note}<ConnectedStudent page={page} keyPart={keyPart} identity={identity} /></div>
  </StudentLayout>;
}

const publicIds = new Set(["home", "course-catalog", "course-details", "resources", "resource-details", "past-papers", "videos", "faq", "contact", "about", "instructor", "terms", "privacy", "cookies", "accessibility", "support", "subjects", "curricula", "grades"]);

export function ConnectedApp({ pathname }: { pathname: string }) {
  const { page, keyPart } = resolve(pathname);
  const { result } = useApi<{ data: PublishedSite }>("/api/v1/site");
  const site = result.phase === "ready" ? result.value.data : undefined;
  const favicon = brandImage(site?.brand?.favicon_media_id);
  useEffect(() => {
    if (!favicon) return;
    const icon = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
    if (!icon) return;
    const previous = icon.href;
    icon.href = favicon;
    return () => { icon.href = previous; };
  }, [favicon]);
  if (page.area !== "public") return <SessionWorkspace key={pathname} page={page} keyPart={keyPart} />;
  if (page.kind === "auth") return <PublicShell page={page} site={site} connected minimal><ConnectedAuth key={pathname} page={page} /></PublicShell>;
  return <PublicShell page={page} site={site} connected><div className="connected-app connected-public">
    {publicIds.has(page.id) ? <ConnectedPublic key={pathname} page={page} keyPart={keyPart} /> :
      <><ConnectedHeading title={page.title} />{page.id === "not-found" ? <Link to="/">Back to BIOPHLO</Link> : <NotConnected />}</>}
  </div></PublicShell>;
}
