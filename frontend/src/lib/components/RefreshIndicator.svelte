<script lang="ts">
	import { RefreshCw } from 'lucide-svelte';
	import {
		refreshAll,
		getLastRefreshedAt,
		getNextRefreshDueAt,
		getRefreshReason,
		isRefreshing,
		isStale
	} from '$lib/stores/dashboard.svelte';
	import { getHeaterOn } from '$lib/stores/equipmentStatus.svelte';
	import { formatRelativeTime } from '$lib/relativeTime';

	/**
	 * The one freshness readout and refresh control for all dashboard data. The store
	 * refreshes on the backend's schedule; this shows how old the data on screen is and,
	 * in the tooltip, when and why the next refresh will happen.
	 */

	// Ticks the relative time. Also bumped on return to the page, so a phone reopened
	// hours later never shows this morning's "Just now" for even a moment.
	let now = $state(Date.now());
	$effect(() => {
		const tick = () => (now = Date.now());
		const interval = setInterval(tick, 30_000);
		document.addEventListener('visibilitychange', tick);
		return () => {
			clearInterval(interval);
			document.removeEventListener('visibilitychange', tick);
		};
	});

	const lastRefreshedAt = $derived(getLastRefreshedAt());
	const refreshing = $derived(isRefreshing());
	const stale = $derived(isStale(now));

	function clock(date: Date): string {
		return date.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
	}

	const label = $derived.by(() => {
		if (stale) {
			return lastRefreshedAt
				? `Couldn't refresh — data from ${clock(lastRefreshedAt)}`
				: "Couldn't load data";
		}
		return lastRefreshedAt ? `Updated ${formatRelativeTime(lastRefreshedAt, now)}` : 'Loading…';
	});

	const tooltip = $derived.by(() => {
		const due = getNextRefreshDueAt();
		if (due === null) return 'Refresh all data';
		const heater = getHeaterOn() ? 'heater on' : 'heater off';
		const why = {
			esp32_aligned: `${heater}, just after the next sensor report`,
			budget: heater,
			scheduled_event: 'just after the next scheduled event'
		}[getRefreshReason() ?? 'budget'];
		return `Next update ${clock(new Date(due))} (${why})`;
	});
</script>

<!-- Stale: `order-last basis-full` drops it onto its own row in the layout's wrapping
     header, so the longer warning never squeezes the title or Owner/Logout on a phone. -->
<div
	data-testid="refresh-indicator"
	title={tooltip}
	class="flex items-center gap-1 text-xs {stale
		? 'order-last basis-full text-amber-400'
		: 'text-slate-400'}"
>
	<span data-testid="refresh-status">{label}</span>
	<button
		type="button"
		data-testid="refresh-all"
		aria-label="Refresh all data"
		onclick={() => refreshAll({ source: 'manual' })}
		disabled={refreshing}
		class="rounded p-1 transition-colors hover:bg-slate-700/50 disabled:opacity-50"
	>
		<RefreshCw class="h-3.5 w-3.5 {refreshing ? 'animate-spin' : ''}" />
	</button>
</div>
