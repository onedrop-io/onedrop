/** Only what error reporting (ADMIN-009) uses, so the lazily loaded chunk leaves out Session Replay and the rest. */
export { browserTracingIntegration, init, setUser } from '@sentry/react';
