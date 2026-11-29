import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/svelte';
import RefreshIndicator from './RefreshIndicator.svelte';
import * as api from '$lib/api';
import { refreshAll, resetDashboardForTests } from '$lib/stores/dashboard.svelte';

vi.mock('$lib/api', () => ({
	api: { getDashboard: vi.fn() }
}));

const getDashboard = vi.mocked(api.api.getDashboard);

function snapshot(heaterOn = false): api.DashboardResponse {
	return {
		generatedAt: new Date().toISOString(),
		refresh: { afterSeconds: 45, reason: 'esp32_aligned' },
		health: {
			status: 'ok',
			ifttt_mode: 'stub',
			equipmentStatus: {
				heater: { on: heaterOn, lastChangedAt: null },
				pump: { on: heaterOn, lastChangedAt: null }
			}
		},
		temperatures: { esp32: null },
		schedule: { jobs: [] },
		heatTarget: null
	};
}

describe('RefreshIndicator', () => {
	beforeEach(() => {
		vi.useFakeTimers({ shouldAdvanceTime: true });
		vi.setSystemTime(new Date('2027-01-15T12:00:00Z'));
		resetDashboardForTests();
		getDashboard.mockReset();
		getDashboard.mockResolvedValue(snapshot(true));
	});

	afterEach(() => {
		vi.useRealTimers();
	});

	it('says how long ago everything was refreshed', async () => {
		await refreshAll();
		vi.setSystemTime(Date.now() + 3 * 60_000);

		render(RefreshIndicator);

		expect(screen.getByTestId('refresh-status').textContent).toContain('Updated 3m ago');
	});

	it('keeps the relative time moving while the page stays open', async () => {
		await refreshAll();
		render(RefreshIndicator);
		expect(screen.getByTestId('refresh-status').textContent).toContain('Just now');

		await vi.advanceTimersByTimeAsync(2 * 60_000);

		expect(screen.getByTestId('refresh-status').textContent).toContain('2m ago');
	});

	it('explains the next update in its tooltip', async () => {
		await refreshAll();

		render(RefreshIndicator);

		const title = screen.getByTestId('refresh-indicator').getAttribute('title') ?? '';
		expect(title).toMatch(/^Next update /);
		expect(title).toContain('heater on');
		expect(title).toContain('sensor report');
	});

	it('refreshes everything when its button is pressed', async () => {
		await refreshAll();
		render(RefreshIndicator);

		await fireEvent.click(screen.getByRole('button', { name: /refresh all data/i }));

		await waitFor(() => expect(getDashboard).toHaveBeenCalledTimes(2));
	});

	it('turns amber and says the data is old once refreshes keep failing', async () => {
		await refreshAll(); // due in 45 s
		getDashboard.mockRejectedValue(new Error('Network error'));
		vi.setSystemTime(Date.now() + 2 * 60_000);
		await refreshAll();

		render(RefreshIndicator);

		const status = screen.getByTestId('refresh-status');
		expect(status.textContent).toContain("Couldn't refresh");
		expect(status.textContent).toContain('data from');
		expect(screen.getByTestId('refresh-indicator').className).toContain('text-amber-400');
	});

	it('says so when nothing has loaded at all', async () => {
		getDashboard.mockRejectedValue(new Error('Network error'));
		await refreshAll();

		render(RefreshIndicator);

		expect(screen.getByTestId('refresh-status').textContent).toContain("Couldn't load data");
	});
});
