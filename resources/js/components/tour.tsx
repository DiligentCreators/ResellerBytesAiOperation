import { router, usePage } from '@inertiajs/react';
import {
    useEffect,
    useId,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import { Button } from '@/components/ui/button';
import {
    stepsForVariant,
    visibleTourSteps,
    type TourStep,
} from '@/lib/tour-steps';
import { cn } from '@/lib/utils';

type TourShared = {
    completed: boolean;
    completed_at: string | null;
    should_auto_start: boolean;
    variant: 'full' | 'short';
};

type NextStepShared = {
    title?: string;
} | null;

type TargetRect = {
    top: number;
    left: number;
    width: number;
    height: number;
};

type CardPlacement = {
    top: number;
    left: number;
};

type Props = {
    /** When true, force the tour open (Take the tour). */
    forceOpen?: boolean;
    onClose?: () => void;
};

const CARD_WIDTH = 384;
const CARD_GAP = 12;
const VIEWPORT_PAD = 16;
const HIGHLIGHT_PAD = 6;

function persistComplete(): void {
    router.post(
        '/tour/complete',
        {},
        {
            preserveScroll: true,
            preserveState: true,
            only: ['tour'],
        },
    );
}

function readTargetRect(selector: string): TargetRect | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const el = document.querySelector(selector);

    if (!(el instanceof HTMLElement)) {
        return null;
    }

    const rect = el.getBoundingClientRect();

    if (rect.width <= 0 || rect.height <= 0) {
        return null;
    }

    return {
        top: rect.top,
        left: rect.left,
        width: rect.width,
        height: rect.height,
    };
}

function placeCard(
    target: TargetRect | null,
    cardHeight: number,
): CardPlacement {
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const maxLeft = Math.max(VIEWPORT_PAD, vw - CARD_WIDTH - VIEWPORT_PAD);
    const maxTop = Math.max(VIEWPORT_PAD, vh - cardHeight - VIEWPORT_PAD);

    if (target === null) {
        return {
            top: Math.min(
                Math.max(VIEWPORT_PAD, (vh - cardHeight) / 2),
                maxTop,
            ),
            left: Math.min(
                Math.max(VIEWPORT_PAD, (vw - CARD_WIDTH) / 2),
                maxLeft,
            ),
        };
    }

    const below = target.top + target.height + CARD_GAP;
    const above = target.top - cardHeight - CARD_GAP;
    const right = target.left + target.width + CARD_GAP;
    const leftSide = target.left - CARD_WIDTH - CARD_GAP;

    const candidates: CardPlacement[] = [
        {
            top: below,
            left: Math.min(Math.max(VIEWPORT_PAD, target.left), maxLeft),
        },
        {
            top: above,
            left: Math.min(Math.max(VIEWPORT_PAD, target.left), maxLeft),
        },
        {
            top: Math.min(Math.max(VIEWPORT_PAD, target.top), maxTop),
            left: right,
        },
        {
            top: Math.min(Math.max(VIEWPORT_PAD, target.top), maxTop),
            left: leftSide,
        },
    ];

    for (const candidate of candidates) {
        if (
            candidate.top >= VIEWPORT_PAD &&
            candidate.left >= VIEWPORT_PAD &&
            candidate.top + cardHeight <= vh - VIEWPORT_PAD &&
            candidate.left + CARD_WIDTH <= vw - VIEWPORT_PAD
        ) {
            return candidate;
        }
    }

    return {
        top: Math.min(Math.max(VIEWPORT_PAD, below), maxTop),
        left: Math.min(Math.max(VIEWPORT_PAD, target.left), maxLeft),
    };
}

function focusableWithin(root: HTMLElement): HTMLElement[] {
    return Array.from(
        root.querySelectorAll<HTMLElement>(
            'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
        ),
    ).filter(
        (el) =>
            !el.hasAttribute('disabled') &&
            el.getAttribute('aria-hidden') !== 'true' &&
            el.tabIndex !== -1,
    );
}

function stepBody(step: TourStep, nextStepTitle?: string | null): string {
    if (step.id !== 'next-step') {
        return step.body;
    }

    if (nextStepTitle && nextStepTitle.trim() !== '') {
        return `${step.body} Right now: ${nextStepTitle}.`;
    }

    return step.body;
}

export function Tour({ forceOpen = false, onClose }: Props) {
    const page = usePage();
    const tour = page.props.tour as TourShared | undefined;
    const nextStep = page.props.nextStep as NextStepShared | undefined;
    const titleId = useId();
    const descriptionId = useId();
    const dialogRef = useRef<HTMLDivElement>(null);
    const previouslyFocused = useRef<HTMLElement | null>(null);
    const [open, setOpen] = useState(false);
    const [index, setIndex] = useState(0);
    const [activeSteps, setActiveSteps] = useState<TourStep[]>([]);
    const [targetRect, setTargetRect] = useState<TargetRect | null>(null);
    const [cardPlacement, setCardPlacement] = useState<CardPlacement>({
        top: 0,
        left: 0,
    });

    const variant = tour?.variant ?? 'full';

    const candidateSteps = useMemo(() => stepsForVariant(variant), [variant]);

    useEffect(() => {
        if (forceOpen) {
            const visible = visibleTourSteps(candidateSteps);
            setActiveSteps(visible);
            setIndex(0);
            setOpen(visible.length > 0);
            return;
        }

        if (tour?.should_auto_start) {
            const visible = visibleTourSteps(candidateSteps);
            setActiveSteps(visible);
            setIndex(0);
            setOpen(visible.length > 0);
        }
    }, [forceOpen, tour?.should_auto_start, candidateSteps]);

    const step = activeSteps[index] ?? null;
    const total = activeSteps.length;
    const isLast = index >= total - 1;

    function closeLocal(): void {
        setOpen(false);
        onClose?.();
    }

    function dismiss(): void {
        persistComplete();
        closeLocal();
    }

    function finish(): void {
        persistComplete();
        closeLocal();
    }

    const dismissRef = useRef(dismiss);
    dismissRef.current = dismiss;

    useLayoutEffect(() => {
        if (!open || step === null) {
            setTargetRect(null);
            return;
        }

        const el = document.querySelector(step.target);

        if (el instanceof HTMLElement) {
            el.scrollIntoView({
                block: 'nearest',
                inline: 'nearest',
                behavior: 'smooth',
            });
        }

        const update = () => {
            const rect = readTargetRect(step.target);
            setTargetRect(rect);
            const cardHeight = dialogRef.current?.offsetHeight ?? 220;
            setCardPlacement(placeCard(rect, cardHeight));
        };

        update();
        const raf = window.requestAnimationFrame(update);

        window.addEventListener('resize', update);
        window.addEventListener('scroll', update, true);

        return () => {
            window.cancelAnimationFrame(raf);
            window.removeEventListener('resize', update);
            window.removeEventListener('scroll', update, true);
        };
    }, [open, step, index]);

    useEffect(() => {
        if (!open) {
            return;
        }

        previouslyFocused.current =
            document.activeElement instanceof HTMLElement
                ? document.activeElement
                : null;

        const focusDialog = () => {
            const root = dialogRef.current;

            if (!root) {
                return;
            }

            const focusables = focusableWithin(root);
            (focusables[0] ?? root).focus();
        };

        const raf = window.requestAnimationFrame(focusDialog);

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                dismissRef.current();
                return;
            }

            if (event.key !== 'Tab' || !dialogRef.current) {
                return;
            }

            const focusables = focusableWithin(dialogRef.current);

            if (focusables.length === 0) {
                event.preventDefault();
                dialogRef.current.focus();
                return;
            }

            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            const active = document.activeElement;

            if (event.shiftKey && active === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && active === last) {
                event.preventDefault();
                first.focus();
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => {
            window.cancelAnimationFrame(raf);
            window.removeEventListener('keydown', onKeyDown);
            previouslyFocused.current?.focus?.();
        };
    }, [open]);

    if (!open || step === null || total === 0) {
        return null;
    }

    const body = stepBody(step, nextStep?.title);
    const highlight = targetRect
        ? {
              top: Math.max(0, targetRect.top - HIGHLIGHT_PAD),
              left: Math.max(0, targetRect.left - HIGHLIGHT_PAD),
              width: targetRect.width + HIGHLIGHT_PAD * 2,
              height: targetRect.height + HIGHLIGHT_PAD * 2,
          }
        : null;

    return (
        <div className="fixed inset-0 z-[60]" role="presentation">
            <button
                type="button"
                className={cn(
                    'absolute inset-0',
                    highlight ? 'bg-transparent' : 'bg-black/50',
                )}
                aria-label="Dismiss tour"
                onClick={dismiss}
            />
            {highlight ? (
                <div
                    aria-hidden
                    data-testid="tour-highlight"
                    className="pointer-events-none absolute z-[61] rounded-md shadow-[0_0_0_9999px_rgba(0,0,0,0.5)] ring-2 ring-brand ring-offset-2 ring-offset-background"
                    style={{
                        top: highlight.top,
                        left: highlight.left,
                        width: highlight.width,
                        height: highlight.height,
                    }}
                />
            ) : null}
            <div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                aria-describedby={descriptionId}
                tabIndex={-1}
                data-testid="tour-dialog"
                data-tour-step={step.id}
                className={cn(
                    'absolute z-[62] w-[min(100%-2rem,24rem)] max-w-md rounded-lg border border-border bg-card p-5 shadow-lg outline-none',
                )}
                style={{
                    top: cardPlacement.top,
                    left: cardPlacement.left,
                }}
            >
                <p
                    className="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                    data-testid="tour-step-counter"
                >
                    Step {index + 1} of {total}
                </p>
                <h2 id={titleId} className="mt-2 text-lg font-semibold">
                    {step.title}
                </h2>
                <p
                    id={descriptionId}
                    className="mt-2 text-sm leading-6 text-muted-foreground"
                >
                    {body}
                </p>
                <div className="mt-5 flex flex-wrap items-center justify-between gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        data-testid="tour-skip"
                        onClick={dismiss}
                    >
                        Skip
                    </Button>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-testid="tour-back"
                            disabled={index === 0}
                            onClick={() =>
                                setIndex((value) => Math.max(0, value - 1))
                            }
                        >
                            Back
                        </Button>
                        {isLast ? (
                            <Button
                                type="button"
                                size="sm"
                                data-testid="tour-done"
                                onClick={finish}
                            >
                                Done
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                size="sm"
                                data-testid="tour-next"
                                onClick={() =>
                                    setIndex((value) =>
                                        Math.min(total - 1, value + 1),
                                    )
                                }
                            >
                                Next
                            </Button>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
