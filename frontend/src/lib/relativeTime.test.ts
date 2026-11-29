import { describe, it, expect } from 'vitest';
import { formatRelativeTime } from './relativeTime';

describe('formatRelativeTime', () => {
	const now = new Date('2027-01-15T12:00:00Z').getTime();
	const ago = (seconds: number) => new Date(now - seconds * 1000);

	it('reads "Never" with no date', () => {
		expect(formatRelativeTime(null, now)).toBe('Never');
	});

	it.each([
		[2, 'Just now'],
		[30, '30s ago'],
		[180, '3m ago'],
		[2 * 3600, '2h ago'],
		[3 * 86400, '3d ago']
	])('%i s ago reads "%s"', (seconds, expected) => {
		expect(formatRelativeTime(ago(seconds), now)).toBe(expected);
	});
});
