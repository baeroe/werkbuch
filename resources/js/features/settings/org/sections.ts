/*
 * The sections of the organisation settings (spec 5.2). The slugs are the contract with the route and the other
 * screens: `/settings/{section}`. Phase 2 brings General, People and Bots (group "Organisation"), Phase 3 the catalogs
 * (workflows, types, properties, labels, relation types and resolutions), Phase 8 the system page in the group
 * "Betrieb", Phase 11 the webhooks before it, WEBU-27 the runners and GitHub between them, WEBU-32 the working rules of the agents ("Agenten") before System, WEBU-135 the MCP servers of the agents after them and WEBU-169 the skills after those: org
 * admins with the catalogs change the rules, members read them; servers and skills are for org admins only. WEBU-76 the automations of every project after the bots (org admins change them, members read). Members read the catalogs, admins change them.
 */

import type { LucideIcon } from 'lucide-react';
import { BadgeCheck, BookMarked, BookText, Bot, Building2, Cpu, GitBranch, Link2, Plug, Server, Shapes, SlidersHorizontal, Tags, Users, Webhook, Workflow, Zap } from 'lucide-react';
import { t, type TranslationKey } from '@/lib/i18n';
import type { OrgPermission } from '../frame/access';

export type SectionSlug = 'general' | 'people' | 'bots' | 'automations' | 'workflows' | 'types' | 'properties' | 'labels' | 'relation-types' | 'resolutions' | 'webhooks' | 'runners' | 'github' | 'agents' | 'mcp-servers' | 'skills' | 'system';

export type SectionGroup = 'organization' | 'catalogs' | 'operations';

export interface SectionDef {
  slug: SectionSlug;
  /** The name of the section; a fixed key, because a slug like `relation-types` is no valid key (P21). */
  labelKey: TranslationKey;
  icon: LucideIcon;
  group: SectionGroup;
  /** The right that changes things in this section. */
  permission: OrgPermission;
  /** What a member gets: the section to read, or the notice that it is for admins. */
  members: 'read' | 'blocked';
}

export const GROUP_NAMES: Record<SectionGroup, TranslationKey> = {
  organization: 'settings.org.group.organization',
  catalogs: 'settings.org.group.catalogs',
  operations: 'settings.org.group.operations',
};

export const SECTIONS: readonly SectionDef[] = [
  { slug: 'general', labelKey: 'settings.org.section.general', icon: Building2, group: 'organization', permission: 'org.manage', members: 'read' },
  { slug: 'people', labelKey: 'settings.org.section.people', icon: Users, group: 'organization', permission: 'org.manage', members: 'blocked' },
  { slug: 'bots', labelKey: 'settings.org.section.bots', icon: Bot, group: 'organization', permission: 'org.manage', members: 'blocked' },
  { slug: 'automations', labelKey: 'settings.org.section.automations', icon: Zap, group: 'organization', permission: 'org.manage', members: 'read' },
  { slug: 'workflows', labelKey: 'settings.org.section.workflows', icon: Workflow, group: 'catalogs', permission: 'org.manage_catalog', members: 'read' },
  { slug: 'types', labelKey: 'settings.org.section.types', icon: Shapes, group: 'catalogs', permission: 'org.manage_catalog', members: 'read' },
  { slug: 'properties', labelKey: 'settings.org.section.properties', icon: SlidersHorizontal, group: 'catalogs', permission: 'org.manage_catalog', members: 'read' },
  { slug: 'labels', labelKey: 'settings.org.section.labels', icon: Tags, group: 'catalogs', permission: 'org.manage_catalog', members: 'read' },
  { slug: 'relation-types', labelKey: 'settings.org.section.relation_types', icon: Link2, group: 'catalogs', permission: 'org.manage_catalog', members: 'read' },
  { slug: 'resolutions', labelKey: 'settings.org.section.resolutions', icon: BadgeCheck, group: 'catalogs', permission: 'org.manage_catalog', members: 'read' },
  { slug: 'webhooks', labelKey: 'settings.org.section.webhooks', icon: Webhook, group: 'operations', permission: 'org.manage', members: 'blocked' },
  { slug: 'runners', labelKey: 'settings.org.section.runners', icon: Cpu, group: 'operations', permission: 'org.manage', members: 'blocked' },
  { slug: 'github', labelKey: 'settings.org.section.github', icon: GitBranch, group: 'operations', permission: 'org.manage', members: 'blocked' },
  { slug: 'agents', labelKey: 'settings.org.section.agents', icon: BookText, group: 'operations', permission: 'org.manage_catalog', members: 'read' },
  { slug: 'mcp-servers', labelKey: 'settings.org.section.mcp_servers', icon: Plug, group: 'operations', permission: 'org.manage', members: 'blocked' },
  { slug: 'skills', labelKey: 'settings.org.section.skills', icon: BookMarked, group: 'operations', permission: 'org.manage', members: 'blocked' },
  { slug: 'system', labelKey: 'settings.org.section.system', icon: Server, group: 'operations', permission: 'org.manage', members: 'blocked' },
];

/** The name of a section in the language of the page (only known after `initI18n`, so it is looked up each time). */
export const sectionLabel = (section: SectionDef): string => t(section.labelKey);

export const findSection = (slug: string): SectionDef | undefined => SECTIONS.find((section) => section.slug === slug);

/** What every section component receives. */
export interface SectionProps {
  /** Why the signed-in person may only read this section, or null when they may change it. */
  readOnlyReason: string | null;
}
