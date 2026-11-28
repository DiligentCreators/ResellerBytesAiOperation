import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Tour } from '@/components/tour';

/**
 * Mounts the first-run tour and listens for replay from the user menu.
 */
export function ProductTourHost() {
    const { tour } = usePage().props as {
        tour?: { should_auto_start?: boolean };
    };
    const [forceOpen, setForceOpen] = useState(false);

    useEffect(() => {
        const onReplay = () => setForceOpen(true);

        window.addEventListener('rbaio:take-tour', onReplay);

        return () => window.removeEventListener('rbaio:take-tour', onReplay);
    }, []);

    useEffect(() => {
        if (tour?.should_auto_start) {
            setForceOpen(false);
        }
    }, [tour?.should_auto_start]);

    return <Tour forceOpen={forceOpen} onClose={() => setForceOpen(false)} />;
}

export function requestProductTour(): void {
    window.dispatchEvent(new Event('rbaio:take-tour'));
}
