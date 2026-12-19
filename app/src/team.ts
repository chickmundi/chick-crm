import { get } from './api';
import { TeamMember } from './types';

let cache: Promise<TeamMember[]> | null = null;

/** People who can be assigned work (loaded once per page view). */
export function loadTeam(): Promise<TeamMember[]> {
  cache ??= get<TeamMember[]>('team').catch(() => {
    cache = null;
    return [];
  });
  return cache;
}
