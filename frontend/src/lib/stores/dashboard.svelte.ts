import {
	api,
	type AllTemperaturesResponse,
	type DashboardResponse,
	type DashboardSectionError,
	type ScheduledJob,
	type TargetTemperatureState
} from '$lib/api';
import { applyHealthResponse } from './equipmentStatus.svelte';
import { hasPendingEdits } from './pendingEdits.svelte';

/**
 * The one owner of dashboard data and of when it is refreshed.
 *
 * Every refresh is a single GET /api/dashboard: one consistent snapshot of equipment
 * state, heat-target settings, temperatures, scheduled jobs and the heat-to-target ETA.
 * The backend's answer also says how long to wait before asking again (`refresh.afterSeconds`),
 * chosen to land just after the ESP32's next report — about once a minute while heating,
 * at most every 10 minutes idle. This store follows that schedule:
 *
 * - a timer fires at the due time, but only fetches if the page is visible;
 * - returning to the page (visibilitychange, a back/forward-cache pageshow, window focus,
 *   the network coming back) fetches at once if the due time has passed — mobile browsers
 *   freeze timers in background tabs, so this is what makes a reopened phone tab current;
 * - otherwise the timer is re-armed for the time remaining.
 *
 * Health goes to the existing equipment/heat-target stores; temperatures, jobs and the
 * ETA live here.
 */

/**
 * - `auto`: timer or return-to-page. Shares an in-flight request, and leaves the job list
 *   alone while a schedule edit is unsaved.
 * - `manual`: the refresh button. `action`: after the user changed server state.
 *   Both always get an answer requested after they were asked for.
 */
export type RefreshSource = 'auto' | 'manual' | 'action';

/** Retry delays after consecutive failures; the last one repeats. */
const FAILURE_BACKOFF_MS = [15_000, 30_000, 60_000];
/** How long past its due time a failed refresh leaves the data before it is called stale. */
const STALE_GRACE_MS = 60_000;

let temperatures = $state<AllTemperaturesResponse | null>(null);
let temperatureError = $state<string | null>(null);
let scheduledJobs = $state<ScheduledJob[]>([]);
let scheduleError = $state<string | null>(null);
let heatTargetEta = $state<TargetTemperatureState | null>(null);
let lastRefreshedAt = $state<Date | null>(null);
let nextRefreshDueAt = $state<number | null>(null);
/** The due time the last SUCCESSFUL refresh set — failure retries don't move it. */
let successDueAt = $state<number | null>(null);
let refreshReason = $state<DashboardResponse['refresh']['reason'] | null>(null);
let refreshing = $state(false);
let lastError = $state<string | null>(null);

let failureCount = 0;
let inFlight: Promise<void> | null = null;
let queued: Promise<void> | null = null;
let timer: ReturnType<typeof setTimeout> | null = null;
let autoRefreshActive = false;
let onUnauthorized: () => void = () => {};

/** A section the server couldn't build: its body is exactly `{ error }`. */
function isSectionError(section: unknown): section is DashboardSectionError {
	return (
		typeof section === 'object' &&
		section !== null &&
		Object.keys(section).length === 1 &&
		typeof (section as DashboardSectionError).error === 'string'
	);
}

/**
 * Fetch the dashboard snapshot and distribute it.
 *
 * Never rejects: failures are recorded in `lastError` (the last good data stays on
 * screen) and retried with backoff; an expired session goes to the unauthorized handler.
 */
export function refreshAll({ source = 'auto' }: { source?: RefreshSource } = {}): Promise<void> {
	if (!inFlight) return start(source);
	if (source === 'auto') return inFlight;
	// The in-flight request was sent before this ask — after a user action its answer may
	// predate the change. Queue one fresh request behind it (coalescing repeated asks).
	queued ??= inFlight.then(() => {
		queued = null;
		return start(source);
	});
	return queued;
}

function start(source: RefreshSource): Promise<void> {
	inFlight = fetchAndApply(source).finally(() => {
		inFlight = null;
	});
	return inFlight;
}

async function fetchAndApply(source: RefreshSource): Promise<void> {
	refreshing = true;
	try {
		const snapshot = await api.getDashboard();
		apply(snapshot, source);
		lastRefreshedAt = new Date();
		lastError = null;
		failureCount = 0;
		refreshReason = snapshot.refresh.reason;
		arm(snapshot.refresh.afterSeconds * 1000);
		successDueAt = nextRefreshDueAt;
	} catch (e) {
		const message = e instanceof Error ? e.message : 'Failed to refresh';
		if (message === 'Unauthorized') {
			disarm();
			onUnauthorized();
			return;
		}
		lastError = message;
		arm(FAILURE_BACKOFF_MS[Math.min(failureCount, FAILURE_BACKOFF_MS.length - 1)]);
		failureCount++;
	} finally {
		refreshing = false;
	}
}

function apply(snapshot: DashboardResponse, source: RefreshSource): void {
	if (!isSectionError(snapshot.health)) {
		applyHealthResponse(snapshot.health);
	}

	if (isSectionError(snapshot.temperatures)) {
		temperatureError = snapshot.temperatures.error;
	} else {
		temperatures = snapshot.temperatures;
		temperatureError = null;
	}

	if (isSectionError(snapshot.schedule)) {
		scheduleError = snapshot.schedule.error;
	} else {
		// An unsaved card edit is held as offsets from the job it was given; swapping that
		// job underneath it would silently shift or drop the edit. Explicit refreshes win.
		if (!(source === 'auto' && hasPendingEdits())) {
			scheduledJobs = snapshot.schedule.jobs;
		}
		scheduleError = null;
	}

	if (snapshot.heatTarget === null) {
		heatTargetEta = null;
	} else if (!isSectionError(snapshot.heatTarget)) {
		heatTargetEta = snapshot.heatTarget;
	}
}

// ── Timing ──────────────────────────────────────────────────────────────────

function arm(delayMs: number): void {
	nextRefreshDueAt = Date.now() + delayMs;
	schedule(delayMs);
}

function disarm(): void {
	if (timer) clearTimeout(timer);
	timer = null;
	nextRefreshDueAt = null;
}

function schedule(delayMs: number): void {
	if (timer) clearTimeout(timer);
	timer = null;
	if (!autoRefreshActive) return;
	timer = setTimeout(onTimer, Math.max(0, delayMs));
}

function onTimer(): void {
	timer = null;
	// Hidden: skip. The return-to-page check fetches once the user can see the result.
	if (document.visibilityState === 'visible') void refreshAll();
}

function onResume(): void {
	if (document.visibilityState !== 'visible') return;
	if (nextRefreshDueAt === null || Date.now() >= nextRefreshDueAt) {
		void refreshAll();
	} else {
		// A background tab's timer may have been frozen or throttled; re-arm for the rest.
		schedule(nextRefreshDueAt - Date.now());
	}
}

function onOnline(): void {
	// Back online after failures: don't wait out the backoff.
	if (lastError !== null) void refreshAll();
	else onResume();
}

/**
 * Follow the backend's refresh schedule and catch up on return to the page.
 * Returns a cleanup function that removes the listeners and the timer.
 */
export function startAutoRefresh(options: { onUnauthorized?: () => void } = {}): () => void {
	autoRefreshActive = true;
	if (options.onUnauthorized) onUnauthorized = options.onUnauthorized;

	document.addEventListener('visibilitychange', onResume);
	window.addEventListener('pageshow', onResume);
	window.addEventListener('focus', onResume);
	window.addEventListener('online', onOnline);

	if (nextRefreshDueAt !== null) schedule(nextRefreshDueAt - Date.now());

	return () => {
		autoRefreshActive = false;
		if (timer) clearTimeout(timer);
		timer = null;
		document.removeEventListener('visibilitychange', onResume);
		window.removeEventListener('pageshow', onResume);
		window.removeEventListener('focus', onResume);
		window.removeEventListener('online', onOnline);
	};
}

// ── Reads ───────────────────────────────────────────────────────────────────

export function getTemperatures(): AllTemperaturesResponse | null {
	return temperatures;
}
export function getTemperatureError(): string | null {
	return temperatureError;
}
export function getScheduledJobs(): ScheduledJob[] {
	return scheduledJobs;
}
export function getScheduleError(): string | null {
	return scheduleError;
}
export function getHeatTargetEta(): TargetTemperatureState | null {
	return heatTargetEta;
}
export function getLastRefreshedAt(): Date | null {
	return lastRefreshedAt;
}
export function getNextRefreshDueAt(): number | null {
	return nextRefreshDueAt;
}
export function getRefreshReason(): DashboardResponse['refresh']['reason'] | null {
	return refreshReason;
}
export function isRefreshing(): boolean {
	return refreshing;
}
export function getLastError(): string | null {
	return lastError;
}

/**
 * True when refreshes are failing and the data on screen is past its schedule: the
 * last successful refresh's due time passed more than a minute ago (or nothing has
 * ever loaded). Takes `now` so a component's ticking clock re-evaluates it.
 */
export function isStale(now: number = Date.now()): boolean {
	if (lastError === null) return false;
	if (successDueAt === null) return true;
	return now > successDueAt + STALE_GRACE_MS;
}

/** Test seam: the store is a module singleton. */
export function resetDashboardForTests(): void {
	disarm();
	temperatures = null;
	temperatureError = null;
	scheduledJobs = [];
	scheduleError = null;
	heatTargetEta = null;
	lastRefreshedAt = null;
	successDueAt = null;
	refreshReason = null;
	refreshing = false;
	lastError = null;
	failureCount = 0;
	inFlight = null;
	queued = null;
	autoRefreshActive = false;
	onUnauthorized = () => {};
}
