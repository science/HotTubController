/**
 * "Just now" / "30s ago" / "3m ago" / "2h ago" / "3d ago" — how long before `now` a
 * date was. `now` is passed in so a component's ticking clock drives re-renders.
 */
export function formatRelativeTime(date: Date | null, now: number = Date.now()): string {
	if (!date) return 'Never';

	const seconds = Math.floor((now - date.getTime()) / 1000);

	if (seconds < 5) return 'Just now';
	if (seconds < 60) return `${seconds}s ago`;
	if (seconds < 3600) return `${Math.floor(seconds / 60)}m ago`;
	if (seconds < 86400) return `${Math.floor(seconds / 3600)}h ago`;
	return `${Math.floor(seconds / 86400)}d ago`;
}
