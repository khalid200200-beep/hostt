import React from 'react';
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { DeploymentPipelineBar } from './DeploymentPipelineBar';

describe('DeploymentPipelineBar UI Component', () => {
    it('renders beginner plain-language Arabic state labels when LIVE', () => {
        render(<DeploymentPipelineBar currentState="LIVE" locale="ar" uiMode="beginner" />);
        expect(screen.getAllByText('يعمل الآن بنجاح').length).toBeGreaterThanOrEqual(1);
    });

    it('renders technical state codes in English Advanced mode', () => {
        render(<DeploymentPipelineBar currentState="HEALTH_CHECK" locale="en" uiMode="advanced" />);
        expect(screen.getAllByText('HEALTH_CHECK').length).toBeGreaterThanOrEqual(1);
    });

    it('renders honest failure alert and explanation when deployment state is FAILED', () => {
        render(
            <DeploymentPipelineBar
                currentState="FAILED"
                locale="en"
                uiMode="beginner"
                errorMessage="Candidate container failed health check on /health"
            />
        );
        expect(screen.getByRole('alert')).toBeDefined();
        expect(screen.getByText(/Candidate container failed health check/)).toBeDefined();
    });
});
