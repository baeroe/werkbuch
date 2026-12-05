/*
 * The MCP servers of the organisation (spec MCP-Server 4), managed by org admins in the session. Saving replaces a
 * server as a whole; a header or variable sent without a value keeps the one stored under its name.
 */

import type { McpServer, McpServerKind, ProjectMcpServer } from '@/types';
import type { Page } from './client';
import { allPages } from './client';
import { del, get, getPage, post, put } from './http';

/** A header or variable: `value` `null` keeps the stored value of that name. */
export interface McpServerValue {
  name: string;
  value: string | null;
}

/** What saving takes: the fields of the kind, the others `null`. */
export interface McpServerInput {
  id?: string;
  name: string;
  slug: string;
  kind: McpServerKind;
  active: boolean;
  url: string | null;
  headers: McpServerValue[] | null;
  command: string | null;
  args: string[] | null;
  env: McpServerValue[] | null;
}

const path = (id: string) => `/mcp-servers/${encodeURIComponent(id)}`;

/** Every MCP server (all pages), by name. */
export function listMcpServers(): Promise<Page<McpServer>> {
  return allPages((cursor) => getPage<McpServer>('/mcp-servers', { cursor }));
}

/** Creates a server (no `id`) or replaces one (`PUT`, the id is never in the body). */
export async function saveMcpServer({ id, ...input }: McpServerInput): Promise<McpServer> {
  return (id ? await put<{ data: McpServer }>(path(id), input) : await post<{ data: McpServer }>('/mcp-servers', input)).data;
}

export function deleteMcpServer(id: string): Promise<void> {
  return del<void>(path(id));
}

const projectPath = (projectId: string) => `/projects/${encodeURIComponent(projectId)}/mcp-servers`;

/** The MCP servers of a project (spec MCP-Server 5, its admins): every active one and every one switched on there. */
export async function listProjectMcpServers(projectId: string): Promise<ProjectMcpServer[]> {
  return (await get<{ data: ProjectMcpServer[] }>(projectPath(projectId))).data;
}

/** Sets which servers the project switches on, as a whole (org admins, in the session). */
export async function setProjectMcpServers({ projectId, ids }: { projectId: string; ids: string[] }): Promise<ProjectMcpServer[]> {
  return (await put<{ data: ProjectMcpServer[] }>(projectPath(projectId), { mcp_server_ids: ids })).data;
}
