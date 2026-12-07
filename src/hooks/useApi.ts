import { useCallback, useEffect, useState } from "react";
import { apiRequest } from "../lib/api";

type Result<T> =
  | { phase: "loading" }
  | { phase: "ready"; value: T }
  | { phase: "error"; error: unknown };

export function useApi<T>(path: string | null) {
  const [revision, setRevision] = useState(0);
  const [response, setResponse] = useState<{ key: string; result: Result<T> }>();
  const refresh = useCallback(() => setRevision((value) => value + 1), []);
  const key = `${path ?? ""}|${revision}`;

  useEffect(() => {
    if (!path) return;
    const controller = new AbortController();
    void apiRequest<T>(path, { signal: controller.signal })
      .then((value) => { if (!controller.signal.aborted) setResponse({ key, result: { phase: "ready", value } }); })
      .catch((error: unknown) => { if (!controller.signal.aborted) setResponse({ key, result: { phase: "error", error } }); });
    return () => controller.abort();
  }, [path, key]);

  const result: Result<T> = response?.key === key ? response.result : { phase: "loading" };
  return { result, refresh };
}
