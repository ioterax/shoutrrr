import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import ConnectLinkedIn from '../connect-linkedin';

const { post } = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { post },
}));

const organizations = [
    {
        id: '103',
        urn: 'urn:li:organization:103',
        name: 'Page A',
        vanityName: 'a',
    },
    {
        id: '104',
        urn: 'urn:li:organization:104',
        name: 'Page B',
        vanityName: 'b',
    },
];
const pageSelection = {
    nonce: 'one-use',
    title: 'Choose pages',
    hint: 'Select a page',
    submit: 'Connect pages',
    cancel: 'Cancel',
};

afterEach(() => vi.clearAllMocks());

describe('organization picker', () => {
    it('sends only explicitly selected organization ids to the new endpoint', () => {
        render(
            <ConnectLinkedIn
                person={null}
                organizations={organizations}
                pageSelection={pageSelection}
            />,
        );
        const button = screen.getByRole('button', {
            name: pageSelection.submit,
        });
        expect(button).toBeDisabled();
        expect(screen.getAllByRole('checkbox')).toHaveLength(2);
        expect(
            screen.getByRole('link', { name: pageSelection.cancel }),
        ).toHaveAttribute('href', '/accounts');
        fireEvent.click(screen.getByText('Page B'));
        expect(button).toBeEnabled();
        fireEvent.click(button);
        expect(post).toHaveBeenCalledWith(
            '/accounts/connect/organization-pages',
            { nonce: 'one-use', pages: ['104'] },
            expect.any(Object),
        );
    });

    it('keeps the existing personal selection on its original route', () => {
        render(
            <ConnectLinkedIn
                person={{
                    remoteAccountId: '11',
                    handle: 'person',
                    displayName: null,
                    avatarUrl: null,
                }}
                organizations={organizations}
            />,
        );
        fireEvent.click(
            screen.getByRole('button', { name: 'Connect selected' }),
        );
        expect(post).toHaveBeenCalledWith(
            '/accounts/connect/linkedin/pages',
            { selected: [{ type: 'person' }] },
            expect.any(Object),
        );
    });
});
