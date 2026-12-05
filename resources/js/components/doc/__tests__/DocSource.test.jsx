import React from 'react';
import { render, screen } from '@testing-library/react';
import { describe, it, expect } from 'vitest';
import DocSource from '../DocSource';

const doxygenRoute = {
    docSource: 'doxygen',
    doxygenAliases: 'ALIASES += papyrus-status{1}="\\\\papyrus-status \\\\1"\nALIASES += papyrus-response{1}="\\\\papyrus-response \\\\1"',
};

describe('DocSource', () => {
    it('shows the Doxyfile ALIASES when the method is documented in Doxygen', () => {
        const { container } = render(<DocSource route={doxygenRoute} />);

        expect(container.textContent).toContain('Documentation source');
        expect(container.textContent).toContain('doxygen');
        expect(container.textContent).toContain('ALIASES += papyrus-status');
        expect(container.textContent).toContain('ALIASES += papyrus-response');
    });

    it('renders nothing extra for a docblock-documented route', () => {
        const { container } = render(<DocSource route={{ docSource: 'docblock' }} />);

        expect(container.textContent).toContain('docblock');
        expect(container.textContent).not.toContain('ALIASES');
    });

    it('renders nothing when the route carries no source', () => {
        const { container } = render(<DocSource route={{}} />);

        expect(container.textContent).toBe('');
    });
});
