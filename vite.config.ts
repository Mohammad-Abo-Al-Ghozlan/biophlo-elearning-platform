import { defineConfig, loadEnv, type ProxyOptions } from "vite";
import react from "@vitejs/plugin-react";

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), ["VITE_BIOPHLO_", "BIOPHLO_"]);
  const connected = env.VITE_BIOPHLO_API_MODE === "true";
  const target = env.BIOPHLO_LOCAL_API_TARGET || "http://127.0.0.1:8000";
  if (connected && !/^http:\/\/127\.0\.0\.1:\d{1,5}$/.test(target)) {
    throw new Error("BIOPHLO_LOCAL_API_TARGET must be a loopback HTTP origin for the local Vite proxy.");
  }
  const backendPaths = "^/(api/v1(?:/|$)|up(?:\\?|$)|sanctum/|login(?:\\?|$)|logout(?:\\?|$)|register(?:\\?|$)|email/|forgot-password(?:\\?|$)|reset-password(?:\\?|$)|mfa(?:/|\\?|$))";
  const proxy: Record<string, ProxyOptions> | undefined = connected ? { [backendPaths]: { target } } : undefined;
  return {
    plugins: [react()],
    server: { port: 4173, strictPort: connected, allowedHosts: ["terminal.local"], proxy },
    preview: { port: 4174, strictPort: connected, allowedHosts: ["terminal.local"], proxy },
  };
});
