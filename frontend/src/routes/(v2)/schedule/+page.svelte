<script lang="ts">
	import { api } from '$lib/api';
	import { canSchedule, canConfigure } from '$lib/roles';
	import { foldScheduledEvents, getTimezoneOffset, type LogicalEvent } from '$lib/scheduleUtils';
	import { skipEvent, pauseEvent, cancelEvent, makePermanentEvent } from '$lib/scheduleActions';
	import { refreshAll, getScheduledJobs, getScheduleError } from '$lib/stores/dashboard.svelte';
	import {
		getTargetTempF,
		getScheduleMode,
		getDynamicMode,
		getTimezone as getConfiguredTimezone
	} from '$lib/stores/heatTargetSettings.svelte';
	import EventCard from '$lib/components/EventCard.svelte';

	let { data } = $props();
	const allowed = $derived(canSchedule(data.user?.role));
	const owner = $derived(canConfigure(data.user?.role));

	// Jobs come from the shared dashboard store (loaded by the layout, refreshed on the
	// backend's schedule). `error` is this page's own action failures; a failed schedule
	// section of the snapshot shows when there is none.
	const jobs = $derived(getScheduledJobs());
	let error = $state<string | null>(null);
	const shownError = $derived(error ?? getScheduleError());

	// Logical events, "which runs next?" first — a recurring event appears once, and a
	// recurring parent + its override one-off fold into ONE adjusted card.
	const events = $derived(foldScheduledEvents(jobs));

	// After a change, re-fetch the whole snapshot so every tab agrees.
	function loadJobs() {
		return refreshAll({ source: 'action' });
	}

	async function handleSkip(e: LogicalEvent) {
		try {
			await skipEvent(e);
			await loadJobs();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to skip';
		}
	}
	async function handleUnskip(e: LogicalEvent) {
		try {
			await api.unskipScheduledJob(e.key);
			await loadJobs();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to unskip';
		}
	}
	// Errors propagate: the card shows a refused pause's explanation inline.
	async function handlePause(e: LogicalEvent) {
		await pauseEvent(e);
		await loadJobs();
	}
	async function handleResume(e: LogicalEvent) {
		try {
			await api.resumeScheduledJob(e.key);
			await loadJobs();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to resume';
		}
	}
	async function handleRunOnce(e: LogicalEvent) {
		try {
			await api.runOnceScheduledJob(e.key);
			await loadJobs();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to set run once';
		}
	}
	async function handleCancelRunOnce(e: LogicalEvent) {
		try {
			await api.cancelRunOnceScheduledJob(e.key);
			await loadJobs();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to cancel run once';
		}
	}
	async function handleCancel(e: LogicalEvent) {
		try {
			await cancelEvent(e);
			await loadJobs();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to cancel';
		}
	}
	// Override management for adjusted cards (an override is created on Home, but it's
	// managed wherever the card renders).
	async function handleClearOverride(e: LogicalEvent) {
		try {
			await api.clearOverrideNext(e.key);
			await loadJobs();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to reset';
		}
	}
	async function handleMakePermanent(e: LogicalEvent) {
		try {
			await makePermanentEvent(e);
			await loadJobs();
		} catch (err) {
			error = err instanceof Error ? err.message : 'Failed to make permanent';
		}
	}
	async function handleSaveTemp(jobId: string, tempF: number) {
		await api.updateScheduledJobTemp(jobId, tempF);
		await loadJobs();
	}
	// Quick ± adjust of a one-off heat-to-target (time and/or temp), moved in place.
	async function handleReschedule(jobId: string, scheduledTime: string, tempF?: number) {
		await api.rescheduleOneOff(jobId, scheduledTime, tempF);
		await loadJobs();
	}
	// Same ± adjust for a recurring event: changes the everyday daily time/temp in place.
	async function handleRescheduleRecurring(jobId: string, time: string, tempF?: number) {
		await api.rescheduleRecurring(jobId, time, tempF);
		await loadJobs();
	}
	// Switch ONE job between a fixed temperature and the ambient curve; the household
	// default in Setup is untouched.
	async function handleSetHeatMode(jobId: string, dynamic: boolean) {
		await api.setScheduledJobHeatMode(jobId, dynamic);
		await loadJobs();
	}

	// ---- Add-heating sheet ----
	let showAdd = $state(false);
	let addAction = $state<'heat-to-target' | 'pump-run'>('heat-to-target');
	let addTemp = $state(103);
	let addDynamic = $state(false);
	let addTime = $state('06:30');
	let addRecurring = $state(true);
	let addDate = $state('');
	let adding = $state(false);
	let addError = $state<string | null>(null);

	const whenVerb = $derived(getScheduleMode() === 'ready_by' ? 'Ready by' : 'Start at');

	function openAdd() {
		addAction = 'heat-to-target';
		addTemp = getTargetTempF();
		// Seeded from the household default; the job keeps whatever it's created with.
		addDynamic = getDynamicMode();
		addTime = '06:30';
		addRecurring = true;
		const tomorrow = new Date();
		tomorrow.setDate(tomorrow.getDate() + 1);
		addDate = tomorrow.toISOString().split('T')[0];
		addError = null;
		showAdd = true;
	}

	async function submitAdd() {
		if (!addTime) {
			addError = 'Pick a time';
			return;
		}
		if (!addRecurring && !addDate) {
			addError = 'Pick a date';
			return;
		}
		adding = true;
		addError = null;
		try {
			const params =
				addAction === 'heat-to-target'
					? { target_temp_f: addTemp, dynamic: addDynamic }
					: undefined;
			if (addRecurring) {
				await api.scheduleJob(addAction, addTime, true, params, getConfiguredTimezone());
			} else {
				const dt = `${addDate}T${addTime}:00${getTimezoneOffset()}`;
				await api.scheduleJob(addAction, dt, false, params);
			}
			await loadJobs();
			showAdd = false;
		} catch (e) {
			addError = e instanceof Error ? e.message : 'Failed to add';
		} finally {
			adding = false;
		}
	}
</script>

<section data-testid="v2-schedule" class="flex flex-col gap-3">
	<div class="flex items-center justify-between">
		<h2 class="text-sm uppercase tracking-wide text-slate-300">Schedule</h2>
		{#if allowed}
			<button
				type="button"
				onclick={openAdd}
				data-testid="schedule-add"
				class="rounded-lg bg-orange-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-orange-500"
				>+ Add heating</button
			>
		{/if}
	</div>

	{#if !allowed}
		<p class="text-sm text-slate-500">Scheduling isn't available for your role.</p>
	{:else}
		{#if shownError}<p class="text-sm text-red-400">{shownError}</p>{/if}

		{#if showAdd}
			<div
				data-testid="schedule-add-sheet"
				class="flex flex-col gap-3 rounded-xl border border-slate-700 bg-slate-800/50 p-4"
			>
				<div class="grid grid-cols-2 gap-2">
					<button
						type="button"
						onclick={() => (addAction = 'heat-to-target')}
						class="rounded-lg border px-3 py-2 text-sm {addAction === 'heat-to-target'
							? 'border-orange-500 bg-orange-500/10 text-orange-300'
							: 'border-slate-600 text-slate-300'}">Heat to target</button
					>
					<button
						type="button"
						onclick={() => (addAction = 'pump-run')}
						class="rounded-lg border px-3 py-2 text-sm {addAction === 'pump-run'
							? 'border-cyan-500 bg-cyan-500/10 text-cyan-300'
							: 'border-slate-600 text-slate-300'}">Pump cycle</button
					>
				</div>

				{#if addAction === 'heat-to-target'}
					<!-- The mode is stamped onto the job now, so it keeps this setting even if
					     the household default changes later. -->
					<div class="grid grid-cols-2 gap-2">
						<button
							type="button"
							onclick={() => (addDynamic = false)}
							data-testid="add-mode-fixed"
							aria-pressed={!addDynamic}
							class="rounded-lg border px-3 py-2 text-sm {!addDynamic
								? 'border-orange-500 bg-orange-500/10 text-orange-300'
								: 'border-slate-600 text-slate-300'}">Fixed temperature</button
						>
						<button
							type="button"
							onclick={() => (addDynamic = true)}
							data-testid="add-mode-dynamic"
							aria-pressed={addDynamic}
							class="rounded-lg border px-3 py-2 text-sm {addDynamic
								? 'border-sky-500 bg-sky-500/10 text-sky-300'
								: 'border-slate-600 text-slate-300'}">Based on ambient temp</button
						>
					</div>

					<label class="flex items-center justify-between text-sm text-slate-300">
						{addDynamic ? 'If the air sensor is down, heat to' : 'Heat to'}
						<span class="flex items-center gap-1">
							<input
								type="number"
								step="0.25"
								min="80"
								max="110"
								bind:value={addTemp}
								data-testid="add-temp"
								class="w-24 rounded-lg border border-slate-600 bg-slate-700 px-2 py-1 text-right text-slate-100 focus:outline-none focus:ring-2 focus:ring-orange-500"
							/>°F
						</span>
					</label>
				{/if}

				<label class="flex items-center justify-between text-sm text-slate-300">
					{whenVerb}
					<input
						type="time"
						bind:value={addTime}
						data-testid="add-time"
						class="rounded-lg border border-slate-600 bg-slate-700 px-2 py-1 text-slate-100 focus:outline-none focus:ring-2 focus:ring-orange-500"
					/>
				</label>

				<div class="flex items-center gap-2">
					<button
						type="button"
						onclick={() => (addRecurring = true)}
						class="flex-1 rounded-lg border px-3 py-1.5 text-sm {addRecurring
							? 'border-orange-500 bg-orange-500/10 text-orange-300'
							: 'border-slate-600 text-slate-300'}">Daily</button
					>
					<button
						type="button"
						onclick={() => (addRecurring = false)}
						class="flex-1 rounded-lg border px-3 py-1.5 text-sm {!addRecurring
							? 'border-orange-500 bg-orange-500/10 text-orange-300'
							: 'border-slate-600 text-slate-300'}">Once</button
					>
				</div>

				{#if !addRecurring}
					<label class="flex items-center justify-between text-sm text-slate-300">
						On
						<input
							type="date"
							bind:value={addDate}
							data-testid="add-date"
							class="rounded-lg border border-slate-600 bg-slate-700 px-2 py-1 text-slate-100 focus:outline-none focus:ring-2 focus:ring-orange-500"
						/>
					</label>
				{/if}

				{#if addError}<p class="text-sm text-red-400">{addError}</p>{/if}

				<div class="flex justify-end gap-2">
					<button
						type="button"
						onclick={() => (showAdd = false)}
						class="rounded-lg px-3 py-1.5 text-sm text-slate-400 hover:text-slate-200">Cancel</button
					>
					<button
						type="button"
						onclick={submitAdd}
						disabled={adding}
						data-testid="add-submit"
						class="rounded-lg bg-orange-600 px-4 py-1.5 text-sm font-medium text-white hover:bg-orange-500 disabled:opacity-50"
						>Add</button
					>
				</div>
			</div>
		{/if}

		{#if events.length === 0}
			<p class="text-sm text-slate-500" data-testid="schedule-empty">
				No heating scheduled. Add a time to heat automatically.
			</p>
		{:else}
			<div class="flex flex-col gap-2">
				{#each events as event (event.key)}
					<EventCard
						{event}
						canAdjust={allowed}
						canConfigureCurve={owner}
						onSetHeatMode={handleSetHeatMode}
						onSkip={handleSkip}
						onUnskip={handleUnskip}
						onPause={handlePause}
						onResume={handleResume}
						onRunOnce={handleRunOnce}
						onCancelRunOnce={handleCancelRunOnce}
						onCancel={handleCancel}
						onSaveTemp={handleSaveTemp}
						onReschedule={handleReschedule}
						onRescheduleRecurring={handleRescheduleRecurring}
						onClearOverride={handleClearOverride}
						onMakePermanent={handleMakePermanent}
					/>
				{/each}
			</div>
		{/if}
	{/if}
</section>
