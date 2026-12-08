import { useQuery } from '@tanstack/react-query';
import {
  approveSkillProposal,
  deleteSkill,
  getSkill,
  getSkillProposal,
  getSkillVersion,
  listOpenSkillProposals,
  listProjectSkills,
  listSkills,
  listSkillVersions,
  rejectSkillProposal,
  restoreSkillVersion,
  saveSkill,
  setProjectSkills,
} from '@/api/skills';
import { qk } from './keys';
import { useApiMutation } from './mutation';

// everything lies under `qk.skills`: a change anywhere (a new version, an approval) makes the lists, texts and the
// skills of the projects stale together

/** Every skill of the organisation (all pages). */
export function useSkills() {
  return useQuery({ queryKey: qk.skills.list({ pages: 'all' }), queryFn: listSkills });
}

/** One skill with its text; `null` reads nothing. */
export function useSkill(id: string | null) {
  return useQuery({ queryKey: qk.skills.detail(id ?? ''), queryFn: () => getSkill(id!), enabled: id !== null });
}

/** Variable: a `SkillInput` (no `id` creates). */
export function useSaveSkill() {
  return useApiMutation(saveSkill, [qk.skills.all]);
}

/** Variable: the skill id. */
export function useDeleteSkill() {
  return useApiMutation(deleteSkill, [qk.skills.all]);
}

/** The versions of a skill; `null` reads nothing (the dialog is closed). */
export function useSkillVersions(skillId: string | null) {
  return useQuery({ queryKey: qk.skills.list({ versions: skillId }), queryFn: () => listSkillVersions(skillId!), enabled: skillId !== null });
}

/** One version with its text. */
export function useSkillVersion(skillId: string, versionId: string) {
  return useQuery({ queryKey: qk.skills.list({ skillId, versionId }), queryFn: () => getSkillVersion({ skillId, versionId }) });
}

/** Variables: `{ skillId, versionId }`. */
export function useRestoreSkillVersion() {
  return useApiMutation(restoreSkillVersion, [qk.skills.all]);
}

/** Every open proposal (all pages). */
export function useOpenSkillProposals() {
  return useQuery({ queryKey: qk.skills.list({ proposals: 'open' }), queryFn: listOpenSkillProposals });
}

/** One proposal with its text; `null` reads nothing. */
export function useSkillProposal(id: string | null) {
  return useQuery({ queryKey: qk.skills.list({ proposal: id }), queryFn: () => getSkillProposal(id!), enabled: id !== null });
}

/** Variables: `{ id, description?, body? }`. */
export function useApproveSkillProposal() {
  return useApiMutation(approveSkillProposal, [qk.skills.all]);
}

/** Variables: `{ id, reason }`. */
export function useRejectSkillProposal() {
  return useApiMutation(rejectSkillProposal, [qk.skills.all]);
}

/** The skills of a project. */
export function useProjectSkills(projectId: string) {
  return useQuery({ queryKey: qk.skills.list({ project: projectId }), queryFn: () => listProjectSkills(projectId) });
}

/** Variables: `{ projectId, ids }`; the switched-on skills as a whole. */
export function useSetProjectSkills() {
  return useApiMutation(setProjectSkills, [qk.skills.all]);
}
