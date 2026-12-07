export type ContentLink = { label: string; target_path: string };
export type SiteBrand = { site_name?: string; logo_media_id?: string; favicon_media_id?: string };
export type PublishedFooter = { groups: { heading: string; links: ContentLink[] }[]; copyright: string | null };
export type PublishedSite = { brand?: SiteBrand; navigation: { links: ContentLink[] }; footer: PublishedFooter };

export function contentPath(value: unknown) {
  return typeof value === "string" && /^\/(?:[a-z0-9-]+(?:\/[a-z0-9-]+)*\/?)?(?:#[a-z][a-z0-9-]*)?$/.test(value) ? value : undefined;
}

export function navLinks(links: ContentLink[]) {
  return links.flatMap(({ label, target_path }) => {
    const href = contentPath(target_path);
    return href ? [{ label, href }] : [];
  });
}

export function brandImage(id?: string) {
  return id && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(id) ? `/api/v1/media/${id}/image` : undefined;
}
