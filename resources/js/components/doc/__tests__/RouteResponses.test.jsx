import React from 'react';
import { render, screen } from '@testing-library/react';
import { describe, it, expect, vi } from 'vitest';
import RouteResponses from '../RouteResponses';

// json-edit-react pulls in a heavy editor; the hook order is what this test is
// about, so the editor is stubbed out.
vi.mock('json-edit-react', () => ({
    JsonEditor: () => <div data-testid="json-editor" />,
}));
vi.mock('@json-edit-react/themes', () => ({
    githubLightTheme: {},
    githubDarkTheme: {},
}));

const withResponses = {
    200: {
        code: 200,
        contentType: 'application/json',
        schema: [{ key: 'id', type: 'integer', required: true }],
        responseExample: { id: 1 },
    },
};

describe('RouteResponses', () => {
    it('keeps the same hook order when a route has no responses', () => {
        // React error #300 is "rendered fewer hooks than expected": the old
        // component returned before its hooks when responses was empty.
        const { rerender } = render(<RouteResponses responses={withResponses} />);
        expect(screen.getByText('200')).toBeTruthy();

        expect(() => rerender(<RouteResponses responses={{}} />)).not.toThrow();
        expect(() => rerender(<RouteResponses responses={undefined} />)).not.toThrow();
        expect(() => rerender(<RouteResponses responses={withResponses} />)).not.toThrow();
        expect(screen.getByText('200')).toBeTruthy();
    });

    it('falls back to the first status code when the response set changes', () => {
        const other = { 404: { code: 404, contentType: 'application/json', schema: [], responseExample: null } };
        const { rerender } = render(<RouteResponses responses={withResponses} />);
        rerender(<RouteResponses responses={other} />);

        expect(screen.getByText('404')).toBeTruthy();
    });
});
