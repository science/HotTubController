import { describe, it, expect, vi, beforeEach } from 'vitest';
import { api } from './api';

describe('API Client', () => {
	beforeEach(() => {
		vi.resetAllMocks();
	});

	it('heaterOn calls correct endpoint', async () => {
		const mockFetch = vi.fn().mockResolvedValue({
			ok: true,
			json: () => Promise.resolve({ success: true, action: 'heater_on', timestamp: '2024-01-01T00:00:00Z' }),
		});
		vi.stubGlobal('fetch', mockFetch);

		const result = await api.heaterOn();

		expect(mockFetch).toHaveBeenCalledWith('/backend/public/api/equipment/heater/on', { method: 'POST', credentials: 'include' });
		expect(result.success).toBe(true);
		expect(result.action).toBe('heater_on');
	});

	it('heaterOff calls correct endpoint', async () => {
		const mockFetch = vi.fn().mockResolvedValue({
			ok: true,
			json: () => Promise.resolve({ success: true, action: 'heater_off', timestamp: '2024-01-01T00:00:00Z' }),
		});
		vi.stubGlobal('fetch', mockFetch);

		const result = await api.heaterOff();

		expect(mockFetch).toHaveBeenCalledWith('/backend/public/api/equipment/heater/off', { method: 'POST', credentials: 'include' });
		expect(result.success).toBe(true);
		expect(result.action).toBe('heater_off');
	});

	it('pumpRun calls correct endpoint', async () => {
		const mockFetch = vi.fn().mockResolvedValue({
			ok: true,
			json: () => Promise.resolve({ success: true, action: 'pump_run', duration: 7200, timestamp: '2024-01-01T00:00:00Z' }),
		});
		vi.stubGlobal('fetch', mockFetch);

		const result = await api.pumpRun();

		expect(mockFetch).toHaveBeenCalledWith('/backend/public/api/equipment/pump/run', { method: 'POST', credentials: 'include' });
		expect(result.success).toBe(true);
		expect(result.action).toBe('pump_run');
		expect(result.duration).toBe(7200);
	});

	it('throws error when request fails', async () => {
		const mockFetch = vi.fn().mockResolvedValue({
			ok: false,
			status: 500,
		});
		vi.stubGlobal('fetch', mockFetch);

		await expect(api.heaterOn()).rejects.toThrow('Request failed');
	});

	describe('pause / resume errors', () => {
		const refusal = "Can't pause right now. Today's run already started at 5:06 AM.";

		it('pauseScheduledJob surfaces the server explanation, not a generic failure', async () => {
			vi.stubGlobal(
				'fetch',
				vi.fn().mockResolvedValue({
					ok: false,
					status: 409,
					json: () => Promise.resolve({ error: refusal, code: 'ready_by_in_flight' })
				})
			);

			await expect(api.pauseScheduledJob('rec-1')).rejects.toThrow(refusal);
		});

		it('resumeScheduledJob surfaces the server explanation too', async () => {
			vi.stubGlobal(
				'fetch',
				vi.fn().mockResolvedValue({
					ok: false,
					status: 400,
					json: () => Promise.resolve({ error: 'Job is not paused' })
				})
			);

			await expect(api.resumeScheduledJob('rec-1')).rejects.toThrow('Job is not paused');
		});
	});

	describe('run once', () => {
		it('runOnceScheduledJob POSTs to the run-once endpoint', async () => {
			const mockFetch = vi.fn().mockResolvedValue({
				ok: true,
				json: () => Promise.resolve({ success: true, runOnceAt: '2026-12-04T07:00:00-08:00' })
			});
			vi.stubGlobal('fetch', mockFetch);

			await api.runOnceScheduledJob('rec-1');

			expect(mockFetch.mock.calls[0][0]).toContain('/api/schedule/rec-1/run-once');
			expect(mockFetch.mock.calls[0][1].method).toBe('POST');
		});

		it('cancelRunOnceScheduledJob DELETEs the run-once', async () => {
			const mockFetch = vi.fn().mockResolvedValue({
				ok: true,
				json: () => Promise.resolve({ success: true })
			});
			vi.stubGlobal('fetch', mockFetch);

			await api.cancelRunOnceScheduledJob('rec-1');

			expect(mockFetch.mock.calls[0][0]).toContain('/api/schedule/rec-1/run-once');
			expect(mockFetch.mock.calls[0][1].method).toBe('DELETE');
		});

		it("surfaces the server's refusal", async () => {
			vi.stubGlobal(
				'fetch',
				vi.fn().mockResolvedValue({
					ok: false,
					status: 400,
					json: () => Promise.resolve({ error: 'Job is not paused; run once only applies to a paused job' })
				})
			);

			await expect(api.runOnceScheduledJob('rec-1')).rejects.toThrow('Job is not paused');
		});
	});

	describe('target temperature', () => {
		it('heatToTarget calls correct endpoint with target temperature', async () => {
			const mockFetch = vi.fn().mockResolvedValue({
				ok: true,
				json: () =>
					Promise.resolve({
						active: true,
						target_temp_f: 103.5,
						started_at: '2026-01-13T12:00:00Z'
					})
			});
			vi.stubGlobal('fetch', mockFetch);

			const result = await api.heatToTarget(103.5);

			expect(mockFetch).toHaveBeenCalledWith('/backend/public/api/equipment/heat-to-target', {
				method: 'POST',
				credentials: 'include',
				headers: {
					'Content-Type': 'application/json'
				},
				body: JSON.stringify({ target_temp_f: 103.5 })
			});
			expect(result.active).toBe(true);
			expect(result.target_temp_f).toBe(103.5);
		});

		it('getTargetTempStatus calls correct endpoint', async () => {
			const mockFetch = vi.fn().mockResolvedValue({
				ok: true,
				json: () =>
					Promise.resolve({
						active: true,
						target_temp_f: 103.5,
						started_at: '2026-01-13T12:00:00Z'
					})
			});
			vi.stubGlobal('fetch', mockFetch);

			const result = await api.getTargetTempStatus();

			expect(mockFetch).toHaveBeenCalledWith('/backend/public/api/equipment/heat-to-target', {
				method: 'GET',
				credentials: 'include'
			});
			expect(result.active).toBe(true);
			expect(result.target_temp_f).toBe(103.5);
		});

		it('getTargetTempStatus returns inactive state when not heating', async () => {
			const mockFetch = vi.fn().mockResolvedValue({
				ok: true,
				json: () =>
					Promise.resolve({
						active: false,
						target_temp_f: null
					})
			});
			vi.stubGlobal('fetch', mockFetch);

			const result = await api.getTargetTempStatus();

			expect(result.active).toBe(false);
			expect(result.target_temp_f).toBeNull();
		});

		it('cancelTargetTemp calls correct endpoint', async () => {
			const mockFetch = vi.fn().mockResolvedValue({
				ok: true,
				json: () =>
					Promise.resolve({
						success: true,
						message: 'Target heating cancelled'
					})
			});
			vi.stubGlobal('fetch', mockFetch);

			const result = await api.cancelTargetTemp();

			expect(mockFetch).toHaveBeenCalledWith('/backend/public/api/equipment/heat-to-target', {
				method: 'DELETE',
				credentials: 'include'
			});
			expect(result.success).toBe(true);
		});
	});
});
