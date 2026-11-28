export type TourStepId =
    | 'next-step'
    | 'nav-my-whmcs'
    | 'connection-badge'
    | 'health-score'
    | 'nav-fix-issues'
    | 'nav-reports'
    | 'nav-alerts';

export type TourStep = {
    id: TourStepId;
    target: string;
    title: string;
    body: string;
    /** When true, included in the short tour for invited non-owner members. */
    shortTour?: boolean;
};

export const tourSteps: TourStep[] = [
    {
        id: 'next-step',
        target: '[data-tour="next-step"]',
        title: 'Your next step',
        body: 'This card always tells you the one thing to do next.',
        shortTour: true,
    },
    {
        id: 'nav-my-whmcs',
        target: '[data-tour="nav-my-whmcs"]',
        title: 'My WHMCS',
        body: 'Connect your WHMCS here. You download a small add-on and paste one key. About 10 minutes.',
    },
    {
        id: 'connection-badge',
        target: '[data-tour="connection-badge"]',
        title: 'Connection status',
        body: 'This shows if your WHMCS is talking to us. Green means Online. If it is grey after 10 minutes, we show you what to check.',
    },
    {
        id: 'health-score',
        target: '[data-tour="health-score"]',
        title: 'Health score',
        body: '100 means nothing needs attention. Each problem we find lowers it. Fix problems to bring it back up.',
    },
    {
        id: 'nav-fix-issues',
        target: '[data-tour="nav-fix-issues"]',
        title: 'Fix issues',
        body: "Problems we find are listed here in plain words. Pick 'Show me how' for steps, or 'Fix it for me' when your plan includes it.",
        shortTour: true,
    },
    {
        id: 'nav-reports',
        target: '[data-tour="nav-reports"]',
        title: 'Reports',
        body: 'Every week we email a short report. You can also see what we fixed and how much time it saved.',
        shortTour: true,
    },
    {
        id: 'nav-alerts',
        target: '[data-tour="nav-alerts"]',
        title: 'Alerts',
        body: 'Add your email or Slack so we tell you the moment something breaks. Then you are done.',
        shortTour: true,
    },
];

export function stepsForVariant(
    variant: 'full' | 'short' = 'full',
): TourStep[] {
    if (variant === 'short') {
        return tourSteps.filter((step) => step.shortTour);
    }

    return tourSteps;
}

/**
 * Keep steps whose targets are presently visible in the viewport/layout.
 * Hidden or missing targets (collapsed sidebar, mobile, wrong page) are skipped.
 */
export function visibleTourSteps(
    steps: TourStep[],
    isVisible: (selector: string) => boolean = defaultTargetVisible,
): TourStep[] {
    return steps.filter((step) => isVisible(step.target));
}

export function defaultTargetVisible(selector: string): boolean {
    if (typeof document === 'undefined') {
        return false;
    }

    const el = document.querySelector(selector);

    if (!(el instanceof HTMLElement)) {
        return false;
    }

    const style = window.getComputedStyle(el);

    if (
        style.display === 'none' ||
        style.visibility === 'hidden' ||
        style.opacity === '0'
    ) {
        return false;
    }

    const rect = el.getBoundingClientRect();

    return rect.width > 0 && rect.height > 0;
}
