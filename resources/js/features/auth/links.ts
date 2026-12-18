import { cx } from '@/components/ui/cx';

/** The text links of the screens before signing in. */
export function linkClass(extra?: string): string {
  return cx('inline-flex h-8 items-center rounded-chip px-2 text-ui font-medium text-accent-text underline-offset-2 hover:underline', extra);
}
