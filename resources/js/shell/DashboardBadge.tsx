/*
 * The count of „Zu tun“ on the dashboard (WEBU-249, spec Zu tun 7.3): the number of entries of the query the dashboard
 * shows (`useTodo`), so both always agree; in the sidebar and the rail it is the only number (WEBU-250). It shows from 1
 * on and stops at "99+"; at 0 there is none. The link says the count („Dashboard, 3 zu tun“), the badge is a picture of
 * it, hidden from screen readers, so the count is read once.
 */

import { cx } from '@/components/ui/cx';
import { useTodo } from '@/hooks/questions';
import { intlLocale, t } from '@/lib/i18n';

/** Above this the badge says "99+"; the name of the link keeps the whole number. */
const MAX_SHOWN = 99;

const LOOK = {
  // a pill at the end of the sidebar row
  full: 'h-5 min-w-5 shrink-0 px-1.5',
  // on the corner of the rail's icon
  rail: 'absolute -top-1 -right-1 h-4 min-w-4 px-1 leading-none',
} as const;

const formatCount = (count: number) => new Intl.NumberFormat(intlLocale()).format(count);

const useTodoCount = () => useTodo().data?.length ?? 0;

/** The name of a dashboard link: "Dashboard", with entries in „Zu tun“ "Dashboard, 3 zu tun". */
export function useDashboardName(): string {
  const count = useTodoCount();
  return count === 0 ? t('shell.nav.dashboard') : t('shell.nav.dashboard_count', { count: formatCount(count) });
}

export function DashboardBadge({ look }: { look: keyof typeof LOOK }) {
  const count = useTodoCount();
  if (count === 0) return null;
  return (
    <span
      data-dashboard-badge
      aria-hidden="true"
      className={cx('inline-flex items-center justify-center rounded-full bg-accent text-2xs font-semibold text-on-accent tabular-nums', LOOK[look])}
    >
      {count > MAX_SHOWN ? `${formatCount(MAX_SHOWN)}+` : formatCount(count)}
    </span>
  );
}
