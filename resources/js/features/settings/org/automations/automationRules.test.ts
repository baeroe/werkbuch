import { describe, expect, it } from 'vitest';
import { MAX_DAYS, parseDays } from './automationRules';

describe('parseDays', () => {
  it.each([
    ['30', 30],
    [' 7 ', 7],
    ['1', 1],
    ['365', 365],
    ['3650', 3650],
  ])('reads %j as %i days', (text, days) => {
    expect(parseDays(text)).toBe(days);
  });

  it.each(['', '0', '-3', '1,5', '2.5', 'abc', '1e3', '12 Tage', '3651', '99999999999999999999'])('refuses %j', (text) => {
    expect(parseDays(text)).toBeNull();
  });

  it('stops where the server stops', () => {
    expect(MAX_DAYS).toBe(3650);
  });
});
