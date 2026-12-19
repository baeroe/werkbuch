/*
 * The count of „Zu tun“ on the dashboard (WEBU-249, spec Zu tun 7.3): the number of entries of the query the dashboard
 * shows (`useTodo`), so both always agree; in the sidebar and the rail like the inbox's (`CountBadge`). The link says the
 * count („Dashboard, 3 zu tun“), the badge is hidden from screen readers.
 */

import { useTodo } from '@/hooks/questions';
import { intlLocale, t } from '@/lib/i18n';
import { CountBadge } from './InboxBadge';

const useTodoCount = () => useTodo().data?.length ?? 0;

/** The name of a dashboard link: "Dashboard", with entries in „Zu tun“ "Dashboard, 3 zu tun". */
export function useDashboardName(): string {
  const count = useTodoCount();
  return count === 0 ? t('shell.nav.dashboard') : t('shell.nav.dashboard_count', { count: new Intl.NumberFormat(intlLocale()).format(count) });
}

export function DashboardBadge({ look }: { look: 'full' | 'rail' }) {
  return <CountBadge count={useTodoCount()} look={look} data-dashboard-badge />;
}
