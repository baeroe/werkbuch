/*
 * The frame every screen lives in (spec 5.2): the sidebar from md on, below it a top bar whose menu opens the same
 * content as a drawer; the live connection (`LiveHost`) and its banner above the screen; the preview panel of an item
 * beside the screen; the create dialog, the command palette, the follow-up questions of the item commands and the
 * shortcut help above everything. The shell's shortcuts and commands are registered here.
 */

import { useEffect, useRef, type ReactNode } from 'react';
import { ItemDialogsHost } from '@/components/fields/ItemDialogs';
import { ImageViewerHost } from '@/editor/ImageViewer';
import { cx } from '@/components/ui/cx';
import { InPageLink } from '@/components/ui/InPageLink';
import { toast } from '@/components/ui/toast';
import { t } from '@/lib/i18n';
import { useSharedProps } from '@/lib/page';
import { HelpOverlay } from '@/lib/shortcuts/HelpOverlay';
import { useUiStore } from '@/store/ui';
import { useShellBindings } from './bindings';
import { CreateHost } from './CreateHost';
import { LiveHost } from './LiveHost';
import { LiveIndicator } from './LiveIndicator';
import { MobileBar } from './MobileBar';
import { PaletteHost } from './PaletteHost';
import { PeekHost } from './PeekHost';
import { Sidebar } from './Sidebar';

/** How long a flashed error with a way on stays: its sentence is longer, and the person may follow it (A721). */
export const FLASH_LINK_MS = 20_000;

/**
 * Shows what the server flashed once per visit: a message of success (`status`, e.g. the welcome after accepting an
 * invitation) and an error (an expired page, a refusal); an error with a link offers that page as a link in a new tab.
 */
function useFlash(): void {
  const { flash } = useSharedProps();
  // every visit brings a new `flash` object, also when the text is the same as before
  const shown = useRef<typeof flash | null>(null);
  useEffect(() => {
    if (shown.current === flash) return;
    shown.current = flash;
    if (flash.status) toast({ title: flash.status, tone: 'success' });
    const link = flash.error_link;
    if (flash.error && link) {
      toast({ title: flash.error, tone: 'error', duration: FLASH_LINK_MS, stack: true, action: { label: link.label, href: link.url, onClick: () => {} } });
    } else if (flash.error) toast({ title: flash.error, tone: 'error' });
  }, [flash]);
}

export function Shell({ children }: { children: ReactNode }) {
  useShellBindings();
  useFlash();
  const collapsed = useUiStore((state) => state.sidebarCollapsed);

  return (
    <>
      <InPageLink
        to="main"
        className="sr-only rounded-ctl bg-surface px-3 py-2 text-ui font-semibold text-ink shadow-elev-2 focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-60"
      >
        {t('shell.skip_to_content')}
      </InPageLink>
      <MobileBar />
      <Sidebar />
      <main
        id="main"
        tabIndex={-1}
        data-focus-ring="none"
        className={cx('min-w-0 px-4 pt-3 pb-(--main-pb) outline-none [--main-pb:6rem]', collapsed ? 'md:pl-20' : 'md:pl-[calc(var(--side-w)+2rem)]')}
      >
        <LiveIndicator />
        {children}
      </main>
      <LiveHost />
      <PeekHost />
      <CreateHost />
      <PaletteHost />
      <ItemDialogsHost />
      <ImageViewerHost />
      <HelpOverlay />
    </>
  );
}
