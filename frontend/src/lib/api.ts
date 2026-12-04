import { base } from '$app/paths';

export interface ApiResponse {
	success: boolean;
	action: string;
	timestamp: string;
	duration?: number;
}

export interface ScheduledJob {
	jobId: string;
	action: string;
	scheduledTime: string;
	createdAt: string;
	recurring: boolean;
	timezone?: string;
	params?: {
		target_temp_f?: number;
		ready_by_time?: string;
		timezone?: string;
		override_of?: string;
		/**
		 * This job's own heat mode: true → follow the ambient curve, false → heat to
		 * target_temp_f. Absent on jobs created before per-job mode existed — those
		 * inherit the household default at run time (see jobIsDynamic).
		 */
		dynamic?: boolean;
	};
	skipped?: boolean;
	skipDate?: string;
	resumeDate?: string;
	/** Recurring only: paused indefinitely — the cron fires but does nothing until resumed. */
	paused?: boolean;
	pausedAt?: string;
	/**
	 * Recurring + paused only: the next scheduled run goes ahead once, then the job stays
	 * paused. `runOnceAt` is when that run lands as the person sees it (the ready-by time
	 * for a ready-by job), computed by the backend from the real cron entry.
	 */
	runOnce?: boolean;
	runOnceAt?: string;
}

export interface ScheduleListResponse {
	jobs: ScheduledJob[];
}

export interface User {
	username: string;
	role: string;
	created_at: string;
}

export interface TemperatureData {
	water_temp_f: number | null;
	water_temp_c: number | null;
	ambient_temp_f: number | null;
	ambient_temp_c: number | null;
	device_name: string;
	timestamp: string;
	source?: string;
	device_id?: string;
	uptime_seconds?: number;
	sensors?: Esp32Sensor[];
	error?: string;
	error_code?: string;
}

export interface AllTemperaturesResponse {
	esp32: TemperatureData | null;
}

export type SensorRole = 'water' | 'ambient' | 'unassigned';

export interface Esp32Sensor {
	address: string;
	temp_c: number;
	temp_f?: number;
	role: SensorRole;
	calibration_offset: number;
	name: string;
}

export interface Esp32SensorListResponse {
	sensors: Esp32Sensor[];
}

export interface SensorUpdateRequest {
	role?: SensorRole;
	calibration_offset?: number;
	name?: string;
}

export interface SensorUpdateResponse {
	sensor: {
		address: string;
		role: SensorRole;
		calibration_offset: number;
		name: string;
	};
}

export interface EquipmentState {
	on: boolean;
	lastChangedAt: string | null;
}

export interface EquipmentStatus {
	heater: EquipmentState;
	pump: EquipmentState;
}

export interface CalibrationPoint {
	ambient_f: number;
	water_target_f: number;
}

export interface CalibrationPoints {
	cold: CalibrationPoint;
	comfort: CalibrationPoint;
	hot: CalibrationPoint;
}

export interface HeatTargetSettings {
	enabled: boolean;
	target_temp_f: number;
	timezone: string;
	schedule_mode?: 'start_at' | 'ready_by';
	stall_grace_period_minutes?: number;
	stall_timeout_minutes?: number;
	/** The DEFAULT stamped onto new jobs (and the mode for manual "Heat now") — not retroactive. */
	dynamic_mode?: boolean;
	calibration_points?: CalibrationPoints;
	/**
	 * What the ambient curve would pick right now. Present only for an authenticated
	 * caller (it carries an outdoor-air reading), and null when heat-to-target is off.
	 */
	dynamic_preview?: DynamicTargetPreview | null;
}

export interface LastStallEvent {
	timestamp: string;
	current_temp_f: number;
	target_temp_f: number;
	reason: string;
}

export interface HealthResponse {
	status: string;
	ifttt_mode: string;
	equipmentStatus: EquipmentStatus;
	blindsEnabled?: boolean;
	heatTargetSettings?: HeatTargetSettings;
	lastStallEvent?: LastStallEvent;
}

export interface DynamicTargetInfo {
	dynamic_mode: boolean;
	ambient_temp_f: number | null;
	computed_target_f: number;
	static_target_f: number;
	segment?: string;
	clamped: boolean;
	fallback: boolean;
	fallback_reason?: string;
	/** Why this target was chosen: the job's own flag, or the household default. */
	source?: 'per_job' | 'global_default';
}

/**
 * A live projection of the curve — the same shape a heat records, minus the fields that
 * only exist once a specific heat has committed to a static fallback.
 */
export type DynamicTargetPreview = Omit<
	DynamicTargetInfo,
	'dynamic_mode' | 'static_target_f' | 'source'
>;

export interface TargetTemperatureState {
	active: boolean;
	target_temp_f: number | null;
	started_at?: string;
	heating?: boolean;
	heater_turned_on?: boolean;
	heater_turned_off?: boolean;
	target_reached?: boolean;
	current_temp_f?: number;
	error?: string;
	dynamic_target_info?: DynamicTargetInfo;
	eta?: {
		eta_timestamp: string;
		minutes_remaining: number;
		heating_velocity: number;
		target_temp_f: number;
		projected: boolean;
	};
}

/** A dashboard section the server couldn't build; the other sections still arrive. */
export interface DashboardSectionError {
	error: string;
}

/**
 * GET /api/dashboard — everything the dashboard shows in one snapshot. Each section is
 * the body of the endpoint it mirrors. `refresh` is the backend's instruction for when to
 * ask again: aligned just after the ESP32's next projected report, within 1 min while
 * heating / 10 min idle, and pulled in by an imminent scheduled event.
 */
export interface DashboardResponse {
	generatedAt: string;
	refresh: {
		afterSeconds: number;
		reason: 'esp32_aligned' | 'budget' | 'scheduled_event';
	};
	health: HealthResponse | DashboardSectionError;
	temperatures: AllTemperaturesResponse | DashboardSectionError;
	schedule: ScheduleListResponse | DashboardSectionError;
	/** Null when heat-to-target mode is off. */
	heatTarget: TargetTemperatureState | DashboardSectionError | null;
}

export interface HeatingSession {
	heater_on_at: string;
	heater_off_at: string;
	start_temp_f: number;
	end_temp_f: number;
	heating_velocity_f_per_min: number;
	startup_lag_minutes: number;
	overshoot_degrees_f: number;
	duration_minutes: number;
}

export interface HeatingCharacteristics {
	heating_velocity_f_per_min: number | null;
	startup_lag_minutes: number | null;
	overshoot_degrees_f: number | null;
	cooling_coefficient_k: number | null;
	cooling_data_points: number;
	cooling_r_squared: number | null;
	max_cooling_k: number | null;
	sessions_analyzed: number;
	sessions: HeatingSession[];
	generated_at: string;
}

export interface HeatingCharacteristicsResponse {
	results: HeatingCharacteristics | null;
	message?: string;
}

export interface UserListResponse {
	users: User[];
}

export interface CreateUserResponse {
	username: string;
	password: string;
	role: string;
	message: string;
}

// API base path - backend is at {base}/backend/public
const API_BASE = `${base}/backend/public`;

/**
 * The server's own explanation for a failed request (its JSON `error`), falling back
 * to a generic message when the body is missing or isn't JSON.
 */
async function failureMessage(response: Response): Promise<string> {
	try {
		const body = await response.json();
		return body?.error || 'Request failed';
	} catch {
		return 'Request failed';
	}
}

async function post<T = ApiResponse>(endpoint: string): Promise<T> {
	const response = await fetch(`${API_BASE}${endpoint}`, {
		method: 'POST',
		credentials: 'include'
	});
	if (!response.ok) {
		if (response.status === 401) {
			throw new Error('Unauthorized');
		}
		throw new Error(await failureMessage(response));
	}
	return response.json();
}

async function postJson<T>(endpoint: string, data: object): Promise<T> {
	const response = await fetch(`${API_BASE}${endpoint}`, {
		method: 'POST',
		credentials: 'include',
		headers: {
			'Content-Type': 'application/json'
		},
		body: JSON.stringify(data)
	});
	if (!response.ok) {
		if (response.status === 401) {
			throw new Error('Unauthorized');
		}
		const errorBody = await response.json().catch(() => ({}));
		throw new Error(errorBody.error || 'Request failed');
	}
	return response.json();
}

async function get<T>(endpoint: string): Promise<T> {
	const response = await fetch(`${API_BASE}${endpoint}`, {
		method: 'GET',
		credentials: 'include'
	});
	if (!response.ok) {
		if (response.status === 401) {
			throw new Error('Unauthorized');
		}
		if (response.status === 403) {
			throw new Error('Forbidden');
		}
		// Try to extract error message from response body
		const errorBody = await response.json().catch(() => ({}));
		throw new Error(errorBody.error || 'Request failed');
	}
	return response.json();
}

async function del(endpoint: string): Promise<{ success: boolean }> {
	const response = await fetch(`${API_BASE}${endpoint}`, {
		method: 'DELETE',
		credentials: 'include'
	});
	if (!response.ok) {
		if (response.status === 401) {
			throw new Error('Unauthorized');
		}
		if (response.status === 403) {
			throw new Error('Forbidden');
		}
		throw new Error(await failureMessage(response));
	}
	return response.json();
}

async function put<T>(endpoint: string, data: object): Promise<T> {
	const response = await fetch(`${API_BASE}${endpoint}`, {
		method: 'PUT',
		credentials: 'include',
		headers: {
			'Content-Type': 'application/json'
		},
		body: JSON.stringify(data)
	});
	if (!response.ok) {
		if (response.status === 401) {
			throw new Error('Unauthorized');
		}
		if (response.status === 403) {
			throw new Error('Forbidden');
		}
		const errorBody = await response.json().catch(() => ({}));
		throw new Error(errorBody.error || 'Request failed');
	}
	return response.json();
}

export const api = {
	// Health/status endpoint
	getHealth: () => get<HealthResponse>('/api/health'),
	getDashboard: () => get<DashboardResponse>('/api/dashboard'),

	heaterOn: () => post('/api/equipment/heater/on'),
	heaterOff: () => post('/api/equipment/heater/off'),
	pumpRun: () => post('/api/equipment/pump/run'),

	// Blinds endpoints (optional feature)
	blindsOpen: () => post('/api/blinds/open'),
	blindsClose: () => post('/api/blinds/close'),

	// Temperature endpoints
	getTemperature: () => get<TemperatureData>('/api/temperature'),
	getAllTemperatures: () => get<AllTemperaturesResponse>('/api/temperature/all'),

	// Schedule endpoints
	scheduleJob: (
		action: string,
		scheduledTime: string,
		recurring: boolean = false,
		params?: { target_temp_f?: number; dynamic?: boolean },
		timezone?: string
	) => postJson<ScheduledJob>('/api/schedule', { action, scheduledTime, recurring, ...params, ...(timezone ? { timezone } : {}) }),
	listScheduledJobs: () => get<ScheduleListResponse>('/api/schedule'),
	cancelScheduledJob: (jobId: string) => del(`/api/schedule/${jobId}`),
	updateScheduledJobTemp: (jobId: string, targetTempF: number) =>
		put<ScheduledJob>(`/api/schedule/${jobId}/target-temp`, { target_temp_f: targetTempF }),
	// Switch one job between a fixed temperature and the ambient-matched curve. Affects
	// only that job — the household default in Setup is untouched.
	setScheduledJobHeatMode: (jobId: string, dynamic: boolean) =>
		put<ScheduledJob>(`/api/schedule/${jobId}/heat-mode`, { dynamic }),
	skipScheduledJob: (jobId: string) => post(`/api/schedule/${jobId}/skip`),
	unskipScheduledJob: (jobId: string) => del(`/api/schedule/${jobId}/skip`),
	// Pause a recurring job until resumed (unlike skip, which covers one run).
	pauseScheduledJob: (jobId: string) => post(`/api/schedule/${jobId}/pause`),
	resumeScheduledJob: (jobId: string) => del(`/api/schedule/${jobId}/pause`),
	// While paused: let the next scheduled run go ahead, then stay paused (inverse of skip).
	runOnceScheduledJob: (jobId: string) => post(`/api/schedule/${jobId}/run-once`),
	cancelRunOnceScheduledJob: (jobId: string) => del(`/api/schedule/${jobId}/run-once`),
	// "Adjust just the next run" of a recurring job: skip it + a mode-aware one-off
	// override at the new HH:MM time/temp. clearOverrideNext undoes back to the default.
	overrideNextOccurrence: (jobId: string, scheduledTime: string, target_temp_f: number) =>
		postJson<{ success: boolean; override: ScheduledJob }>(
			`/api/schedule/${jobId}/override-next`,
			{ scheduledTime, target_temp_f }
		),
	clearOverrideNext: (jobId: string) => del(`/api/schedule/${jobId}/override-next`),
	// Move a one-off to a new time (and optionally temp) in place — preserves the job id,
	// so a heat is never dropped by a failed recreate. One-off (non-recurring) jobs only.
	rescheduleOneOff: (jobId: string, scheduledTime: string, target_temp_f?: number) =>
		put<{ success: boolean; job: ScheduledJob }>(`/api/schedule/${jobId}/reschedule`, {
			scheduledTime,
			...(target_temp_f !== undefined ? { target_temp_f } : {})
		}),
	// Change a recurring job's everyday daily time (and optionally temp) in place — same
	// endpoint, but the time is a bare "HH:MM" wall clock. Ready-by parents recompute
	// their wake-up cron server-side; the job id (and Home's override folding) survives.
	rescheduleRecurring: (jobId: string, time: string, target_temp_f?: number) =>
		put<{ success: boolean; job: ScheduledJob }>(`/api/schedule/${jobId}/reschedule`, {
			scheduledTime: time,
			...(target_temp_f !== undefined ? { target_temp_f } : {})
		}),

	// User management endpoints (admin only)
	listUsers: () => get<UserListResponse>('/api/users'),
	createUser: (username: string, password: string, role: string = 'user') =>
		postJson<CreateUserResponse>('/api/users', { username, password, role }),
	deleteUser: (username: string) => del(`/api/users/${username}`),
	updateUserPassword: (username: string, password: string) =>
		put<{ success: boolean }>(`/api/users/${username}/password`, { password }),

	// ESP32 sensor configuration endpoints
	listEsp32Sensors: () => get<Esp32SensorListResponse>('/api/esp32/sensors'),
	updateEsp32Sensor: (address: string, data: SensorUpdateRequest) =>
		put<SensorUpdateResponse>(`/api/esp32/sensors/${encodeURIComponent(address)}`, data),

	// Target temperature endpoints
	heatToTarget: (target_temp_f: number) =>
		postJson<TargetTemperatureState>('/api/equipment/heat-to-target', { target_temp_f }),
	getTargetTempStatus: () => get<TargetTemperatureState>('/api/equipment/heat-to-target'),
	cancelTargetTemp: () => del('/api/equipment/heat-to-target'),

	// Heat-target settings endpoints (shared backend settings)
	getHeatTargetSettings: () => get<HeatTargetSettings>('/api/settings/heat-target'),
	updateHeatTargetSettings: (
		enabled: boolean,
		target_temp_f: number,
		timezone?: string,
		schedule_mode?: 'start_at' | 'ready_by',
		stall_grace_period_minutes?: number,
		stall_timeout_minutes?: number,
		dynamic_mode?: boolean,
		calibration_points?: CalibrationPoints
	) =>
		put<HeatTargetSettings & { message: string }>('/api/settings/heat-target', {
			enabled,
			target_temp_f,
			...(timezone !== undefined && { timezone }),
			...(schedule_mode !== undefined && { schedule_mode }),
			...(stall_grace_period_minutes !== undefined && { stall_grace_period_minutes }),
			...(stall_timeout_minutes !== undefined && { stall_timeout_minutes }),
			...(dynamic_mode !== undefined && { dynamic_mode }),
			...(calibration_points !== undefined && { calibration_points })
		}),
	// Write-level: set ONLY the saved default target temp (Home "Heat now" dial).
	// Leaves enabled + all admin-only config untouched; existing jobs keep their own temp.
	setDefaultTargetTemp: (target_temp_f: number) =>
		put<HeatTargetSettings & { message: string }>('/api/settings/heat-target/temp', {
			target_temp_f
		}),

	// Heating characteristics analysis (admin only)
	getHeatingCharacteristics: () =>
		get<HeatingCharacteristicsResponse>('/api/admin/heating-characteristics'),
	generateHeatingCharacteristics: (lookbackDays?: number) => {
		const params = lookbackDays ? `?lookback_days=${lookbackDays}` : '';
		return post<HeatingCharacteristicsResponse>(`/api/admin/heating-characteristics/generate${params}`);
	}
};
