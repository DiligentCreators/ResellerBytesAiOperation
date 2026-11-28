import { describe, expect, it } from 'vitest';
import { deriveConnectWizardSteps } from './connect-wizard-state';

describe('deriveConnectWizardSteps', () => {
    it('starts on download when nothing is connected', () => {
        expect(
            deriveConnectWizardSteps({
                hasIntegration: false,
                credentialsSaved: false,
                hasHeartbeat: false,
                hasSnapshot: false,
            }),
        ).toEqual(['current', 'todo', 'todo', 'todo', 'todo']);
    });

    it('keeps create-connection current until the file is acknowledged', () => {
        expect(
            deriveConnectWizardSteps({
                hasIntegration: true,
                credentialsSaved: false,
                hasHeartbeat: false,
                hasSnapshot: false,
            }),
        ).toEqual(['done', 'current', 'todo', 'todo', 'todo']);
    });

    it('advances to activate after the connection file is saved', () => {
        expect(
            deriveConnectWizardSteps({
                hasIntegration: true,
                credentialsSaved: true,
                hasHeartbeat: false,
                hasSnapshot: false,
            }),
        ).toEqual(['done', 'done', 'current', 'todo', 'todo']);
    });

    it('waits for first contact after heartbeat arrives without a snapshot', () => {
        expect(
            deriveConnectWizardSteps({
                hasIntegration: true,
                credentialsSaved: true,
                hasHeartbeat: true,
                hasSnapshot: false,
            }),
        ).toEqual(['done', 'done', 'done', 'done', 'current']);
    });

    it('marks every step done after the first health check arrives', () => {
        expect(
            deriveConnectWizardSteps({
                hasIntegration: true,
                credentialsSaved: true,
                hasHeartbeat: true,
                hasSnapshot: true,
            }),
        ).toEqual(['done', 'done', 'done', 'done', 'done']);
    });
});
