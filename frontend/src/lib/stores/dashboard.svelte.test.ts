import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import * as apiModule from '$lib/api';
import type { DashboardResponse, ScheduledJob } from '$lib/api';
import {
	refreshAll,
	startAutoRefresh,
	resetDashboardForTests,
	getTemperatures,
	getScheduledJobs,
	getScheduleError,
	getHeatTargetEta,
	getLastRefreshedAt,
	getNextRefreshDueAt,
	getRefreshReason,
	getLastError,
	isStale
} from './dashboard.svelte';
import { getHeaterOn } from './equipmentStatus.svelte';
import { getTargetTempF } from './heatTargetSettings.svelte';
import { registerPendingEdit, clearAllPendingEdits } from './pendingEdits.svelte';

vi.mock('$lib/api', () => ({
	api: { getDashboard: vi.fn() }
}));

const getDashboard = vi.mocked(apiModule.api.getDashboard);

function job(id: string, time = '2027-01-15T14:30:00Z'): ScheduledJob {
	return {
		jobId: id,
		action: 'heat-to-target',
		scheduledTime: time,
		createdAt: '2027-01-01T00:00:00Z',
		recurring: false
	} as ScheduledJob;
}

function response(overrides: Partial<DashboardResponse> = {}): DashboardResponse {
	return {
		generatedAt: new Date().toISOString(),
		refresh: { afterSeconds: 45, reason: 'esp32_aligned' },
		health: {
			status: 'ok',
			ifttt_mode: 'stub',
			equipmentStatus: {
				heater: { on: true, lastChangedAt: null },
				pump: { on: true, lastChangedAt: null }
			},
			heatTargetSettings: { enabled: true, target_temp_f: 101.5 }
		} as DashboardResponse['health'],
		temperatures: {
			esp32: {
				water_temp_f: 99.1,
				water_temp_c: 37.3,
				ambient_temp_f: 60,
				ambient_temp_c: 15.6,
				device_name: 'ESP32 Temperature Sensor',
				timestamp: new Date().toISOString()
			}
		},
		schedule: { jobs: [job('job-1')] },
		heatTarget: { active: true, target_temp_f: 101.5 },
		...overrides
	};
}

function setVisibility(state: 'visible' | 'hidden') {
	Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state });
	document.dispatchEvent(new Event('visibilitychange'));
}

/** Let the awaited getDashboard() promise and its continuations settle. */
async function flush() {
	for (let i = 0; i < 5; i++) await Promise.resolve();
}

describe('dashboard store', () => {
	let stop: (() => void) | null = null;

	beforeEach(() => {
		vi.useFakeTimers();
		vi.setSystemTime(new Date('2027-01-15T12:00:00Z'));
		getDashboard.mockReset();
		getDashboard.mockResolvedValue(response());
		resetDashboardForTests();
		clearAllPendingEdits();
		Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
	});

	afterEach(() => {
		stop?.();
		stop = null;
		vi.useRealTimers();
	});

	describe('refreshAll', () => {
		it('hands every section of the snapshot to the stores that show it', async () => {
			await refreshAll();

			expect(getHeaterOn()).toBe(true);
			expect(getTargetTempF()).toBe(101.5);
			expect(getTemperatures()?.esp32?.water_temp_f).toBe(99.1);
			expect(getScheduledJobs().map((j) => j.jobId)).toEqual(['job-1']);
			expect(getHeatTargetEta()?.active).toBe(true);
			expect(getLastRefreshedAt()?.toISOString()).toBe('2027-01-15T12:00:00.000Z');
			expect(getRefreshReason()).toBe('esp32_aligned');
		});

		it('arms the next refresh for the time the backend asked for', async () => {
			await refreshAll();

			expect(getNextRefreshDueAt()).toBe(Date.now() + 45_000);
		});

		it('keeps the other sections when one section failed on the server', async () => {
			await refreshAll();
			getDashboard.mockResolvedValue(
				response({ schedule: { error: 'crontab unreadable' }, refresh: { afterSeconds: 60, reason: 'budget' } })
			);

			await refreshAll();

			expect(getScheduledJobs().map((j) => j.jobId)).toEqual(['job-1']);
			expect(getScheduleError()).toBe('crontab unreadable');
			expect(getTemperatures()?.esp32?.water_temp_f).toBe(99.1);
		});

		it('clears the ETA when heat-to-target is off', async () => {
			await refreshAll();
			getDashboard.mockResolvedValue(response({ heatTarget: null }));

			await refreshAll();

			expect(getHeatTargetEta()).toBeNull();
		});

		it('shares one request between overlapping automatic refreshes', async () => {
			const a = refreshAll();
			const b = refreshAll();
			await Promise.all([a, b]);

			expect(getDashboard).toHaveBeenCalledTimes(1);
		});

		it('re-fetches after an in-flight request when a user action asks, so the answer postdates the change', async () => {
			let release!: (r: DashboardResponse) => void;
			getDashboard.mockReturnValueOnce(new Promise((r) => (release = r)));

			const auto = refreshAll();
			const action = refreshAll({ source: 'action' });
			release(response());
			await Promise.all([auto, action]);

			expect(getDashboard).toHaveBeenCalledTimes(2);
		});

		it('keeps the last good data on failure and leaves the refresh time alone', async () => {
			await refreshAll();
			const refreshedAt = getLastRefreshedAt();
			vi.advanceTimersByTime(1_000);
			getDashboard.mockRejectedValue(new Error('Network error'));

			await refreshAll();

			expect(getTemperatures()?.esp32?.water_temp_f).toBe(99.1);
			expect(getLastRefreshedAt()).toEqual(refreshedAt);
			expect(getLastError()).toBe('Network error');
		});

		it('hands an expired session to the unauthorized handler', async () => {
			const onUnauthorized = vi.fn();
			stop = startAutoRefresh({ onUnauthorized });
			getDashboard.mockRejectedValue(new Error('Unauthorized'));

			await refreshAll();

			expect(onUnauthorized).toHaveBeenCalledTimes(1);
		});

		it('leaves the job list alone on an automatic refresh while a schedule edit is unsaved', async () => {
			await refreshAll();
			registerPendingEdit({ id: 'card:job-1', describe: () => '', save: async () => {}, discard: () => {} });
			getDashboard.mockResolvedValue(response({ schedule: { jobs: [job('job-2')] } }));

			await refreshAll();

			expect(getScheduledJobs().map((j) => j.jobId)).toEqual(['job-1']);
			// Everything else still updates.
			expect(getLastRefreshedAt()).not.toBeNull();
		});

		it('replaces the job list on a manual refresh even with an unsaved edit', async () => {
			await refreshAll();
			registerPendingEdit({ id: 'card:job-1', describe: () => '', save: async () => {}, discard: () => {} });
			getDashboard.mockResolvedValue(response({ schedule: { jobs: [job('job-2')] } }));

			await refreshAll({ source: 'manual' });

			expect(getScheduledJobs().map((j) => j.jobId)).toEqual(['job-2']);
		});
	});

	describe('startAutoRefresh', () => {
		it('refreshes when the backend-chosen delay elapses', async () => {
			stop = startAutoRefresh();
			await refreshAll();
			expect(getDashboard).toHaveBeenCalledTimes(1);

			await vi.advanceTimersByTimeAsync(44_000);
			expect(getDashboard).toHaveBeenCalledTimes(1);

			await vi.advanceTimersByTimeAsync(1_000);
			expect(getDashboard).toHaveBeenCalledTimes(2);
		});

		it('does not fetch while hidden, then catches up as soon as the page is visible again', async () => {
			stop = startAutoRefresh();
			await refreshAll();
			setVisibility('hidden');

			await vi.advanceTimersByTimeAsync(10 * 60_000);
			expect(getDashboard).toHaveBeenCalledTimes(1);

			setVisibility('visible');
			await flush();
			expect(getDashboard).toHaveBeenCalledTimes(2);
		});

		it('does not fetch on return before the refresh is due, and re-arms for the remainder', async () => {
			stop = startAutoRefresh();
			await refreshAll(); // due in 45 s
			setVisibility('hidden');
			vi.setSystemTime(Date.now() + 20_000); // background tabs may not run timers at all

			setVisibility('visible');
			await flush();
			expect(getDashboard).toHaveBeenCalledTimes(1);

			await vi.advanceTimersByTimeAsync(25_000);
			expect(getDashboard).toHaveBeenCalledTimes(2);
		});

		it('refreshes on a back/forward-cache restore once due', async () => {
			stop = startAutoRefresh();
			await refreshAll();
			vi.setSystemTime(Date.now() + 3 * 3600_000); // the phone sat in a pocket for hours

			const pageshow = new Event('pageshow') as PageTransitionEvent;
			Object.defineProperty(pageshow, 'persisted', { value: true });
			window.dispatchEvent(pageshow);
			await flush();

			expect(getDashboard).toHaveBeenCalledTimes(2);
		});

		it('retries a failed refresh after 15 s, then 30 s, then 60 s', async () => {
			stop = startAutoRefresh();
			getDashboard.mockRejectedValue(new Error('Network error'));
			await refreshAll();
			expect(getDashboard).toHaveBeenCalledTimes(1);

			await vi.advanceTimersByTimeAsync(15_000);
			expect(getDashboard).toHaveBeenCalledTimes(2);

			await vi.advanceTimersByTimeAsync(29_000);
			expect(getDashboard).toHaveBeenCalledTimes(2);
			await vi.advanceTimersByTimeAsync(1_000);
			expect(getDashboard).toHaveBeenCalledTimes(3);

			await vi.advanceTimersByTimeAsync(60_000);
			expect(getDashboard).toHaveBeenCalledTimes(4);
			await vi.advanceTimersByTimeAsync(60_000);
			expect(getDashboard).toHaveBeenCalledTimes(5);
		});

		it('refreshes at once when the network comes back after a failure', async () => {
			stop = startAutoRefresh();
			getDashboard.mockRejectedValueOnce(new Error('Network error'));
			await refreshAll();

			window.dispatchEvent(new Event('online'));
			await flush();

			expect(getDashboard).toHaveBeenCalledTimes(2);
			expect(getLastError()).toBeNull();
		});

		it('stops listening and timing once cleaned up', async () => {
			stop = startAutoRefresh();
			await refreshAll();
			stop();
			stop = null;

			await vi.advanceTimersByTimeAsync(10 * 60_000);
			setVisibility('visible');
			await flush();

			expect(getDashboard).toHaveBeenCalledTimes(1);
		});
	});

	describe('isStale', () => {
		it('is false while the data is within its refresh schedule', async () => {
			await refreshAll();

			expect(isStale(Date.now() + 90_000)).toBe(false);
		});

		it('is true once refreshes have been failing for over a minute past their due time', async () => {
			await refreshAll(); // due in 45 s
			getDashboard.mockRejectedValue(new Error('Network error'));
			vi.setSystemTime(Date.now() + 50_000);
			await refreshAll();

			expect(isStale(Date.now())).toBe(false); // 5 s past due
			expect(isStale(Date.now() + 56_000)).toBe(true); // 61 s past due
		});

		it('is true when the first load failed', async () => {
			getDashboard.mockRejectedValue(new Error('Network error'));
			await refreshAll();

			expect(isStale(Date.now())).toBe(true);
		});
	});
});
