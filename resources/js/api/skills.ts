/*
 * The skills of the organisation (WEBU-166 to WEBU-168), managed by org admins in the session: the catalog with its
 * versions, the open proposals of agents and the skills a project switches on (its admins too). Lists come without
 * texts; one skill, version or proposal is read with its text.
 */

import type { ProjectSkill, Skill, SkillProposal, SkillVersion } from '@/types';
import type { Page } from './client';
import { allPages } from './client';
import { del, get, getPage, one, patch, post, put } from './http';
import { projectPath } from './projects';

/** What saving takes; `name` only when creating (it is fixed afterwards). */
export interface SkillInput {
  id?: string;
  name?: string;
  description: string;
  body: string;
  active: boolean;
}

const path = (id: string) => `/skills/${encodeURIComponent(id)}`;
const proposalPath = (id: string) => `/skill-proposals/${encodeURIComponent(id)}`;

/** Every skill (all pages), by name. */
export function listSkills(): Promise<Page<Skill>> {
  return allPages((cursor) => getPage<Skill>('/skills', { cursor }));
}

/** One skill with its valid text. */
export function getSkill(id: string): Promise<Skill> {
  return one(get<{ data: Skill }>(path(id)));
}

/** Creates a skill (no `id`) or changes one: a new description or text is its next version. */
export async function saveSkill({ id, ...input }: SkillInput): Promise<Skill> {
  return (id ? await patch<{ data: Skill }>(path(id), input) : await post<{ data: Skill }>('/skills', input)).data;
}

export function deleteSkill(id: string): Promise<void> {
  return del<void>(path(id));
}

/** Every version of a skill, newest (the valid one) first, without texts. */
export function listSkillVersions(skillId: string): Promise<Page<SkillVersion>> {
  return allPages((cursor) => getPage<SkillVersion>(`${path(skillId)}/versions`, { cursor }));
}

/** One version with its description and text. */
export function getSkillVersion({ skillId, versionId }: { skillId: string; versionId: string }): Promise<SkillVersion> {
  return one(get<{ data: SkillVersion }>(`${path(skillId)}/versions/${encodeURIComponent(versionId)}`));
}

/** Makes an old version the valid one, as a new version. */
export function restoreSkillVersion({ skillId, versionId }: { skillId: string; versionId: string }): Promise<Skill> {
  return one(post<{ data: Skill }>(`${path(skillId)}/versions/${encodeURIComponent(versionId)}/restore`));
}

/** Every open proposal (all pages), newest first, without texts. */
export function listOpenSkillProposals(): Promise<Page<SkillProposal>> {
  return allPages((cursor) => getPage<SkillProposal>('/skill-proposals', { 'filter[status]': 'open', cursor }));
}

/** One proposal with its text. */
export function getSkillProposal(id: string): Promise<SkillProposal> {
  return one(get<{ data: SkillProposal }>(proposalPath(id)));
}

/** Approves a proposal; with `description` and `body` the admin takes it over with changes. */
export function approveSkillProposal({ id, ...changes }: { id: string; description?: string; body?: string }): Promise<Skill> {
  return one(post<{ data: Skill }>(`${proposalPath(id)}/approve`, changes));
}

/** Rejects a proposal; the reason goes as a comment to the item it came from. */
export function rejectSkillProposal({ id, reason }: { id: string; reason: string }): Promise<SkillProposal> {
  return one(post<{ data: SkillProposal }>(`${proposalPath(id)}/reject`, { reason }));
}

/** The skills of a project (its admins): every active one and every one switched on there. */
export async function listProjectSkills(projectId: string): Promise<ProjectSkill[]> {
  return (await get<{ data: ProjectSkill[] }>(`${projectPath(projectId)}/skills`)).data;
}

/** Sets which skills the project switches on, as a whole (org admins and the admins of the project). */
export async function setProjectSkills({ projectId, ids }: { projectId: string; ids: string[] }): Promise<ProjectSkill[]> {
  return (await put<{ data: ProjectSkill[] }>(`${projectPath(projectId)}/skills`, { skill_ids: ids })).data;
}
