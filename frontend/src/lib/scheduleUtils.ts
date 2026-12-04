import type { DynamicTargetPreview, ScheduledJob } from './api';

/**
 * Get the local timezone offset in ISO 8601 format (e.g., "+05:30", "-08:00")
 */
export function getTimezoneOffset(): string {
	const offset = new Date().getTimezoneOffset();
	const sign = offset <= 0 ? '+' : '-';
	const hours = Math.floor(Math.abs(offset) / 60);
	const minutes = Math.abs(offset) % 60;
	return `${sign}${hours.toString().padStart(2, '0')}:${minutes.toString().padStart(2, '0')}`;
}

/**
 * Parse time string like "6am", "6:30am", "7am" into hours and minutes
 */
function parseTimeString(timeStr: string): { hours: number; minutes: number } {
	const match = timeStr.match(/^(\d{1,2})(?::(\d{2}))?(?:am|pm)?$/i);
	if (!match) {
		throw new Error(`Invalid time string: ${timeStr}`);
	}

	const hours = parseInt(match[1], 10);
	const minutes = match[2] ? parseInt(match[2], 10) : 0;

	return { hours, minutes };
}

/**
 * Format a Date as ISO 8601 string with local timezone offset
 */
function formatWithTimezone(date: Date): string {
	const year = date.getFullYear();
	const month = (date.getMonth() + 1).toString().padStart(2, '0');
	const day = date.getDate().toString().padStart(2, '0');
	const hours = date.getHours().toString().padStart(2, '0');
	const minutes = date.getMinutes().toString().padStart(2, '0');
	const seconds = date.getSeconds().toString().padStart(2, '0');

	return `${year}-${month}-${day}T${hours}:${minutes}:${seconds}${getTimezoneOffset()}`;
}

/**
 * Get the scheduled time as an ISO 8601 string for a quick schedule option.
 *
 * @param option - One of: "+7.5h", "6am", "6:30am", "7am", "7:30am", "8am"
 * @returns ISO 8601 string with timezone offset
 *
 * For relative time (+7.5h): Adds 7.5 hours to current time
 * For absolute times: Returns today's date if time is still in future, otherwise tomorrow
 */
export function getScheduleTime(option: string): string {
	const now = new Date();

	// Handle relative time (+7.5h)
	if (option === '+7.5h') {
		const hoursToAdd = 7.5;
		const scheduledTime = new Date(now.getTime() + hoursToAdd * 60 * 60 * 1000);
		return formatWithTimezone(scheduledTime);
	}

	// Handle absolute times (6am, 6:30am, 7am, 7:30am, 8am)
	const { hours, minutes } = parseTimeString(option);

	const scheduled = new Date(now);
	scheduled.setHours(hours, minutes, 0, 0);

	// If the scheduled time has already passed today, schedule for tomorrow
	if (scheduled <= now) {
		scheduled.setDate(scheduled.getDate() + 1);
	}

	return formatWithTimezone(scheduled);
}

/**
 * The minimal job shape needed to compute the next fire time.
 */
export interface NextOccurrenceJob {
	recurring: boolean;
	scheduledTime: string;
	skipped?: boolean;
	skipDate?: string;
}

/**
 * Parse a clock time ("06:55", "6:55", "06:55:00") into hours and minutes.
 */
function parseClockTime(timeString: string): { hours: number; minutes: number } {
	const [hh, mm] = timeString.split(':');
	return { hours: parseInt(hh, 10), minutes: parseInt(mm ?? '0', 10) };
}

/**
 * Compute the next datetime a job will fire — used to sort events ("which runs
 * next?") and to show "next: tomorrow" on the Home and Schedule surfaces.
 *
 * One-off jobs return their scheduled instant. Recurring daily jobs are evaluated
 * in the viewer's local timezone (which matches the job's IANA timezone in the
 * common single-household case): the next HH:MM at or after `now`, advanced one day
 * if that occurrence is the currently-skipped one (skip auto-resumes the day after).
 */
export function getNextOccurrence(job: NextOccurrenceJob, now: Date = new Date()): Date {
	if (!job.recurring) {
		return new Date(job.scheduledTime);
	}

	const { hours, minutes } = parseClockTime(job.scheduledTime);
	const next = new Date(now);
	next.setHours(hours, minutes, 0, 0);
	if (next.getTime() <= now.getTime()) {
		next.setDate(next.getDate() + 1);
	}

	// A skipped next occurrence doesn't fire; the real next fire is the day after.
	if (job.skipped && job.skipDate) {
		const skip = new Date(job.skipDate);
		if (
			next.getFullYear() === skip.getFullYear() &&
			next.getMonth() === skip.getMonth() &&
			next.getDate() === skip.getDate()
		) {
			next.setDate(next.getDate() + 1);
		}
	}

	return next;
}

/**
 * Format a next-fire datetime relative to now: "Today 6:55 AM", "Tomorrow 6:55 AM",
 * or "Thu, Jun 26 3:00 PM" for anything further out.
 */
export function formatNextFire(date: Date, now: Date = new Date()): string {
	const time = date.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });

	const startOfDay = (d: Date): number => {
		const x = new Date(d);
		x.setHours(0, 0, 0, 0);
		return x.getTime();
	};
	const dayDiff = Math.round((startOfDay(date) - startOfDay(now)) / 86_400_000);

	if (dayDiff === 0) return `Today ${time}`;
	if (dayDiff === 1) return `Tomorrow ${time}`;

	const day = date.toLocaleDateString(undefined, {
		weekday: 'short',
		month: 'short',
		day: 'numeric'
	});
	return `${day} ${time}`;
}

/**
 * A single *logical* scheduled event for the Home "Next up" surface.
 *
 * The backend models an "adjust just the next run" as two jobs — the recurring parent
 * (now skipped for that date) plus a one-off override. Those are one thing to a person,
 * so we fold them into a single entry keyed by the *stable* parent id. The key survives
 * the override churn (each override one-off gets a fresh id), which is what lets the UI
 * keep a card selected across edits instead of re-binding controls to whatever floats to
 * the top of the sort.
 */
export interface LogicalEvent {
	/** Stable selection id: the recurring parent's id, or a standalone one-off's own id. */
	key: string;
	/** The job to display (the override when present, else the base). */
	job: ScheduledJob;
	/** The recurring/base job (its time + temp are the "everyday default"). */
	baseJob: ScheduledJob;
	/** The override one-off, when the next run has been adjusted. */
	overrideJob?: ScheduledJob;
	nextFire: Date;
	recurring: boolean;
	/** The next run has been moved to a one-off time/temp. */
	overridden: boolean;
	/** The next run is skipped (and not overridden); only "Resume" applies. */
	skipped: boolean;
	/**
	 * Paused indefinitely (and not overridden): nothing runs until resumed. `nextFire`
	 * is then only the would-be daily slot, kept so the type stays total — the card
	 * must not present it as a next run.
	 */
	paused: boolean;
	/**
	 * Paused, but its next scheduled run goes ahead once (then it stays paused).
	 * `nextFire` is then that run, as the backend computed it — a real next run.
	 */
	runOnce: boolean;
	resumeDate?: string;
	/** Whether the event can be adjusted from Home — recurring events, or a heat-to-target one-off. */
	adjustable: boolean;
}

/**
 * Build a local Date from a "YYYY-MM-DD" calendar date and an "HH:MM" clock time.
 * Used for skip/resume dates, whose stored offset can't be trusted (see foldScheduledEvents).
 */
function localDateFromParts(dateStr: string, clock: string): Date {
	const [year, month, day] = dateStr.split('-').map(Number);
	const { hours, minutes } = parseClockTime(clock);
	return new Date(year, month - 1, day, hours, minutes, 0, 0);
}

function oneOffEvent(job: ScheduledJob): LogicalEvent {
	return {
		key: job.jobId,
		job,
		baseJob: job,
		nextFire: new Date(job.scheduledTime),
		recurring: false,
		overridden: false,
		skipped: false,
		paused: false,
		runOnce: false,
		// A heat-to-target one-off can be nudged in place from Home (rescheduleOneOff —
		// no skip/override needed, since there's no recurrence). Other one-off actions
		// (e.g. pump) have no time/temp dial there and are edited on the Schedule tab.
		adjustable: job.action === 'heat-to-target'
	};
}

/**
 * Fold the raw jobs list into logical events for the Home "Next up" zone.
 *
 * - A recurring parent and its override one-off collapse into ONE entry (overridden).
 * - A paused recurring event (no override) is marked paused and sorts last: it has no
 *   real next fire. An override beats a pause, because the override one-off still runs.
 * - A skipped recurring event (no override) reports its resume date as the next fire —
 *   derived from the date part, so the backend's "+00:00 on a local date" skip/resume
 *   timestamps can't push it onto the wrong calendar day.
 * - Standalone one-offs pass through; a heat-to-target one-off stays adjustable (moved in
 *   place from Home), while other actions are display-only there and edited on the Schedule tab.
 * - An override whose parent has vanished is shown on its own rather than dropped.
 *
 * - A paused event set to run once keeps `paused` but takes the backend's `runOnceAt` as
 *   its next fire, and sorts with the events that will run.
 *
 * Sorted ascending by next fire ("which runs next?"), paused events last.
 */
export function foldScheduledEvents(jobs: ScheduledJob[], now: Date = new Date()): LogicalEvent[] {
	const groups = new Map<string, { base?: ScheduledJob; override?: ScheduledJob }>();
	const standalone: ScheduledJob[] = [];

	for (const job of jobs) {
		const overrideOf = job.params?.override_of;
		if (overrideOf) {
			const group = groups.get(overrideOf) ?? {};
			group.override = job;
			groups.set(overrideOf, group);
		} else if (job.recurring) {
			const group = groups.get(job.jobId) ?? {};
			group.base = job;
			groups.set(job.jobId, group);
		} else {
			standalone.push(job);
		}
	}

	const events: LogicalEvent[] = [];

	for (const [key, { base, override }] of groups) {
		if (!base) {
			// Override pointing at a parent we can't see — surface it rather than drop it.
			if (override) events.push(oneOffEvent(override));
			continue;
		}
		if (override) {
			events.push({
				key,
				job: override,
				baseJob: base,
				overrideJob: override,
				nextFire: new Date(override.scheduledTime),
				recurring: true,
				overridden: true,
				skipped: false,
				paused: false,
				runOnce: false,
				adjustable: true
			});
		} else if (base.paused) {
			// Checked before skipped: a pause supersedes a one-day skip (the backend drops
			// the skip when pausing, but don't rely on the list agreeing).
			// A run-once's time comes from the backend, which reads the real cron (a
			// ready-by job fires at its wake-up) — never re-derived from the daily clock.
			const runOnce = !!base.runOnce && !!base.runOnceAt;
			events.push({
				key,
				job: base,
				baseJob: base,
				nextFire: runOnce ? new Date(base.runOnceAt!) : getNextOccurrence(base, now),
				recurring: true,
				overridden: false,
				skipped: false,
				paused: true,
				runOnce,
				adjustable: true
			});
		} else if (base.skipped) {
			const nextFire = base.resumeDate
				? localDateFromParts(base.resumeDate.slice(0, 10), base.scheduledTime)
				: getNextOccurrence(base, now);
			events.push({
				key,
				job: base,
				baseJob: base,
				nextFire,
				recurring: true,
				overridden: false,
				skipped: true,
				paused: false,
				runOnce: false,
				resumeDate: base.resumeDate,
				adjustable: true
			});
		} else {
			events.push({
				key,
				job: base,
				baseJob: base,
				nextFire: getNextOccurrence(base, now),
				recurring: true,
				overridden: false,
				skipped: false,
				paused: false,
				runOnce: false,
				adjustable: true
			});
		}
	}

	for (const job of standalone) events.push(oneOffEvent(job));

	// Paused events never run, so they go after everything that will, in daily-slot order —
	// unless set to run once, which is a real next run and sorts by it.
	const idle = (e: LogicalEvent): number => Number(e.paused && !e.runOnce);
	return events.sort((a, b) => idle(a) - idle(b) || a.nextFire.getTime() - b.nextFire.getTime());
}

// ── Shared display/clock helpers (consolidated from Home and EventCard — review F10) ──

const pad2 = (n: number): string => String(n).padStart(2, '0');

/**
 * Format a temperature without trailing zeros: 102 → "102", 102.25 → "102.25".
 */
export function formatTemp(t: number): string {
	return Number.isInteger(t) ? `${t}` : t.toFixed(2).replace(/\.?0+$/, '');
}

/**
 * Shift an "HH:MM" wall clock by whole minutes, wrapping at midnight in either
 * direction (safe against arbitrarily large negative deltas).
 */
export function shiftHHMM(hhmm: string, deltaMin: number): string {
	const { hours, minutes } = parseClockTime(hhmm);
	const total = (hours * 60 + minutes + deltaMin + 1440 * 100) % 1440;
	return `${pad2(Math.floor(total / 60))}:${pad2(total % 60)}`;
}

/**
 * Render an "HH:MM" wall clock in the locale time format ("06:55" → "6:55 AM").
 */
export function formatClockHHMM(hhmm: string): string {
	const { hours, minutes } = parseClockTime(hhmm);
	const d = new Date();
	d.setHours(hours, minutes, 0, 0);
	return d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
}

const ACTION_LABELS: Record<string, string> = {
	'heater-on': 'Heater on',
	'heater-off': 'Heater off',
	'pump-run': 'Run pump'
};

/**
 * Whether a job heats to an ambient-derived target rather than its stored number.
 *
 * A job stamped at creation carries its own flag. A job predating per-job mode carries
 * none and keeps inheriting the household default — which is what lets per-job mode ship
 * with no migration. The default is passed in: this module must stay free of store imports.
 */
export function jobIsDynamic(job: ScheduledJob, defaultDynamic: boolean): boolean {
	return job.params?.dynamic ?? defaultDynamic;
}

/**
 * "Heat to 102.25°F", or "Heat based on ambient temp" for a job that follows the curve.
 *
 * The mode goes in the title in plain words rather than a badge (badges mark exceptions
 * only — review F4), and an ambient-matched card shows NO number: the stored temp is
 * only a sensor-offline fallback, and printing it implies a target the tub won't use.
 */
export function jobTitle(job: ScheduledJob, dynamic = false): string {
	if (job.action === 'heat-to-target' && job.params?.target_temp_f != null) {
		return dynamic ? 'Heat based on ambient temp' : `Heat to ${formatTemp(job.params.target_temp_f)}°F`;
	}
	return ACTION_LABELS[job.action] ?? job.action;
}

/**
 * The live projection line for an expanded ambient-matched card: what the curve would
 * pick right now, framed as "now" because a 6:30 AM job will use 6:30 AM's air.
 *
 * @param preview The current projection, or null when there is none
 * @param staticFallbackF The job's saved temp — what actually gets used if the sensor is down
 */
export function dynamicProjectionLabel(
	preview: DynamicTargetPreview | null | undefined,
	staticFallbackF: number | null | undefined
): string {
	if (!preview) return 'Projection unavailable';

	if (preview.fallback) {
		const saved = staticFallbackF != null ? `saved ${formatTemp(staticFallbackF)}°F` : 'saved temperature';
		return `Air sensor unavailable — this event’s ${saved} will be used`;
	}

	const air = preview.ambient_temp_f != null ? Math.round(preview.ambient_temp_f) : '—';
	const line = `air ${air}° → ≈${formatTemp(preview.computed_target_f)}°F now`;

	// A clamp means the air is off the ends of the curve, so the target has stopped
	// tracking it — say that, or the number looks stuck.
	if (preview.segment === 'clamp_low') return `${line} (below the curve — held at the cold setting)`;
	if (preview.segment === 'clamp_high') return `${line} (above the curve — held at the hot setting)`;
	return line;
}

/**
 * Format a skip/resume date. Uses the date part only — those timestamps carry a
 * misleading +00:00 offset (the date is the local calendar date), so `new Date(iso)`
 * would land a day early west of UTC.
 */
export function resumeLabel(iso?: string): string {
	if (!iso) return '';
	const [y, mo, d] = iso.slice(0, 10).split('-').map(Number);
	return new Date(y, mo - 1, d).toLocaleDateString(undefined, {
		weekday: 'short',
		month: 'short',
		day: 'numeric'
	});
}

/**
 * The user-facing "HH:MM" wall clock of a job: its ready-by time, the recurring
 * HH:MM, else the one-off instant's local clock.
 */
export function jobClock(job: ScheduledJob): string {
	if (job.params?.ready_by_time) return job.params.ready_by_time;
	if (job.recurring) return job.scheduledTime;
	const d = new Date(job.scheduledTime);
	return `${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
}

/**
 * "6:55 AM · 102.25°F" — the everyday default that an override leaves untouched.
 */
export function baseSummary(e: LogicalEvent): string {
	const parts = [formatClockHHMM(jobClock(e.baseJob))];
	if (e.baseJob.params?.target_temp_f != null) {
		parts.push(`${formatTemp(e.baseJob.params.target_temp_f)}°F`);
	}
	return parts.join(' · ');
}

/**
 * Recompose a one-off's instant from its existing calendar date + a new local "HH:MM",
 * so a nudge moves it in place via rescheduleOneOff. Nudges stay within the day.
 */
export function oneOffIso(job: ScheduledJob, clock: string): string {
	const d = new Date(job.scheduledTime);
	const { hours, minutes } = parseClockTime(clock);
	d.setHours(hours, minutes, 0, 0);
	return d.toISOString();
}

/**
 * Quick schedule options available in the UI
 */
export const QUICK_SCHEDULE_OPTIONS = [
	{ label: '+7.5h', value: '+7.5h' },
	{ label: '6am', value: '6am' },
	{ label: '6:30', value: '6:30am' },
	{ label: '7am', value: '7am' },
	{ label: '7:30', value: '7:30am' },
	{ label: '8am', value: '8am' }
] as const;
