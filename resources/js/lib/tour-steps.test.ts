import { describe, expect, it } from 'vitest';
import { stepsForVariant, tourSteps, visibleTourSteps } from './tour-steps';

describe('tour-steps', () => {
    it('defines seven full-tour steps', () => {
        expect(tourSteps).toHaveLength(7);
    });

    it('returns four short-tour steps for invited members', () => {
        const short = stepsForVariant('short');

        expect(short).toHaveLength(4);
        expect(short.map((step) => step.id)).toEqual([
            'next-step',
            'nav-fix-issues',
            'nav-reports',
            'nav-alerts',
        ]);
    });

    it('skips steps whose targets are not visible', () => {
        const visible = new Set([
            '[data-tour="next-step"]',
            '[data-tour="nav-reports"]',
        ]);
        const steps = visibleTourSteps(tourSteps, (selector) =>
            visible.has(selector),
        );

        expect(steps.map((step) => step.id)).toEqual([
            'next-step',
            'nav-reports',
        ]);
    });

    it('does not say two-factor is required in any step', () => {
        for (const step of tourSteps) {
            expect(step.body.toLowerCase()).not.toMatch(/2fa|two-?factor/);
            expect(step.title.toLowerCase()).not.toMatch(/2fa|two-?factor/);
        }
    });

    it('keeps the next-step body generic without a hardcoded WHMCS prompt', () => {
        const next = tourSteps.find((step) => step.id === 'next-step');

        expect(next?.body).toBe(
            'This card always tells you the one thing to do next.',
        );
        expect(next?.body.toLowerCase()).not.toContain('connect your whmcs');
    });
});
