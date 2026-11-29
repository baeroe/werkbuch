import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { listAutomations } from '@/api/automations';
import { currentToasts, resetToasts } from '@/components/ui/toast';
import { TooltipProvider } from '@/components/ui/Tooltip';
import { asUser, resetApi } from '@/test/api';
import OrgSettingsRoute from './OrgSettings';

beforeEach(() => resetApi());
afterEach(() => act(() => resetToasts()));

function renderAutomations(userId = 'u_mara') {
  asUser(userId);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <TooltipProvider>
        <MemoryRouter initialEntries={['/settings/automations']}>
          <Routes>
            <Route path="settings/:section?" element={<OrgSettingsRoute />} />
          </Routes>
        </MemoryRouter>
      </TooltipProvider>
    </QueryClientProvider>,
  );
}

const switchOf = (name: string) => screen.findByRole('switch', { name });
const textbox = (name: string) => screen.findByRole<HTMLInputElement>('textbox', { name });
const toastTitled = (title: string) => currentToasts().find((item) => item.title === title);
const stored = async (key: string) => (await listAutomations()).items.find((entry) => entry.key === key);

describe('Automatisierungen of the organization (WEBU-73/76)', () => {
  it('shows the five automations, one switch each for every project', async () => {
    renderAutomations();

    expect((await switchOf('Auto-Archiv')).getAttribute('aria-checked')).toBe('true');
    expect((await switchOf('Auto-Close')).getAttribute('aria-checked')).toBe('true');
    expect((await switchOf('Eltern schließen')).getAttribute('aria-checked')).toBe('true');
    expect((await switchOf('Assignee beim Start')).getAttribute('aria-checked')).toBe('true');
    expect((await switchOf('Erwähnte Items verknüpfen')).getAttribute('aria-checked')).toBe('true');
    expect((await textbox('Tage nach dem Schließen')).value).toBe('30');
    expect((await textbox('Tage ohne Änderung')).value).toBe('90');
    // no status to choose: auto-close takes the first Canceled status of each workflow
    expect(screen.queryByRole('combobox', { name: /Canceled-Status/ })).toBeNull();
  });

  it('turns an automation off at once and saves it', async () => {
    const user = userEvent.setup();
    renderAutomations();

    await user.click(await switchOf('Eltern schließen'));

    await waitFor(async () => expect((await stored('close_parent'))?.enabled).toBe(false));
    expect(toastTitled('Eltern schließen ausgeschaltet')).toBeTruthy();
  });

  it('saves the days with Enter once, and shows a wrong number at the field', async () => {
    const user = userEvent.setup();
    renderAutomations();
    const days = await textbox('Tage nach dem Schließen');

    await user.clear(days);
    await user.type(days, '0{Enter}');
    expect(await screen.findByText('Die Tage sind eine ganze Zahl von 1 bis 3650.')).toBeTruthy();
    expect(days.getAttribute('aria-invalid')).toBe('true');

    await user.clear(days);
    await user.type(days, '45');
    fireEvent.keyDown(days, { key: 'Enter' });
    fireEvent.blur(days);
    await waitFor(async () => expect((await stored('auto_archive'))?.settings.days).toBe(45));
    await new Promise((resolve) => setTimeout(resolve, 60));
    expect(currentToasts().filter((item) => item.title === 'Auto-Archiv gespeichert')).toHaveLength(1);
  });

  it('lets a member read the automations without changing them', async () => {
    renderAutomations('u_ida');

    const archive = await switchOf('Auto-Archiv');
    expect(archive.hasAttribute('data-disabled')).toBe(true);
    expect((await textbox('Tage nach dem Schließen')).readOnly).toBe(true);
  });
});
