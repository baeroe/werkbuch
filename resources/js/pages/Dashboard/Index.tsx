import { DashboardScreen } from '@/features/dashboard/DashboardScreen';
import { shellLayout } from '@/shell/layout';
import type { AgentActivity } from '@/types';

/** `/`: the dashboard, the start page: „Zu tun“ and what the agents do (WEBU-249). */
export default function Index({ agents }: { agents: AgentActivity[] }) {
  return <DashboardScreen agents={agents} />;
}

Index.layout = shellLayout;
