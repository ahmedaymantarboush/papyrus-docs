import React from 'react';
import { render, screen } from '@testing-library/react';
import { describe, it, expect } from 'vitest';
import ResponseMutations from '../ResponseMutations';

describe('ResponseMutations', () => {
    it('names the class that changes the response and where it does it', () => {
        const { container } = render(
            <ResponseMutations
                mutations={[
                    {
                        by: 'EnvelopeMiddleware',
                        kind: 'envelope',
                        detail: 'EnvelopeMiddleware wraps the response body in a "data" key after the controller',
                        location: 'EnvelopeMiddleware.php:16',
                        envelopeKey: 'data',
                    },
                ]}
            />,
        );

        expect(container.textContent).toContain('Changed after the handler');
        expect(container.textContent).toContain('body wrapped in an envelope');
        expect(container.textContent).toContain('EnvelopeMiddleware');
        expect(container.textContent).toContain('EnvelopeMiddleware.php:16');
    });

    it('shows a handler hook that runs on every exception response', () => {
        const { container } = render(
            <ResponseMutations
                mutations={[
                    {
                        by: 'FixtureHandler',
                        kind: 'transformer',
                        detail: 'FixtureHandler::prepareResponse() runs on every exception response',
                        location: 'FixtureHandler.php:24',
                    },
                ]}
            />,
        );

        expect(container.textContent).toContain('runs on every exception response');
        expect(container.textContent).toContain('FixtureHandler');
    });

    it('renders nothing when the application leaves the response alone', () => {
        const { container } = render(<ResponseMutations mutations={[]} />);
        expect(container.textContent).toBe('');

        const { container: missing } = render(<ResponseMutations />);
        expect(missing.textContent).toBe('');
    });
});
