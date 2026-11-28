export type ConnectWizardStepState = 'done' | 'current' | 'todo';

export type ConnectWizardProgressInput = {
    hasIntegration: boolean;
    credentialsSaved: boolean;
    hasHeartbeat: boolean;
    hasSnapshot: boolean;
};

/**
 * Derive stepper states for the 5-step Connect WHMCS wizard from real progress.
 *
 * 1 Download addon (always available; done once connection exists or later)
 * 2 Create connection
 * 3 Put file on server and activate
 * 4 Add cron
 * 5 Wait for first contact
 */
export function deriveConnectWizardSteps(
    input: ConnectWizardProgressInput,
): ConnectWizardStepState[] {
    const connectionReady = input.hasIntegration && input.credentialsSaved;
    const contacted = input.hasHeartbeat;
    const checked = input.hasSnapshot;

    // Steps 1-4 are instructional; mark done when later real signals exist.
    if (checked) {
        return ['done', 'done', 'done', 'done', 'done'];
    }

    if (contacted) {
        return ['done', 'done', 'done', 'done', 'current'];
    }

    if (connectionReady) {
        // File on server / activate / cron are still ahead until heartbeat.
        return ['done', 'done', 'current', 'todo', 'todo'];
    }

    if (input.hasIntegration) {
        return ['done', 'current', 'todo', 'todo', 'todo'];
    }

    return ['current', 'todo', 'todo', 'todo', 'todo'];
}
