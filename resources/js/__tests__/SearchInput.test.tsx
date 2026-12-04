import { describe, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import SearchInput from '@/Components/SearchInput';

vi.mock('@/contexts/LocaleContext', () => ({
    useLocale: () => ({ t: { common: { actions: { reset: 'Reset' } } } }),
}));

/** Comme la page dépôt : le parent garde le terme et le renvoie en prop à chaque rendu. */
function DepotSearch({ onSearch = () => {} }: { onSearch?: (v: string) => void }) {
    const [search, setSearch] = useState('');
    const [, setTick] = useState(0);

    return (
        <>
            <SearchInput value={search} onChange={(v) => { setSearch(v); onSearch(v); }} />
            <output data-testid="term">{search}</output>
            {/* La réponse serveur : un nouveau rendu du parent, sans changer le terme. */}
            <button type="button" onClick={() => setTick((n) => n + 1)}>response</button>
            <button type="button" onClick={() => setSearch('')}>clear filters</button>
        </>
    );
}

describe('SearchInput', () => {
    it('reports what is typed to the parent', () => {
        render(<DepotSearch />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        fireEvent.change(input, { target: { value: 'Colle' } });

        expect(screen.getByTestId('term').textContent).toBe('Colle');
    });

    it('does not report while the keyboard is composing a word, only when it ends', () => {
        const onSearch = vi.fn();
        render(<DepotSearch onSearch={onSearch} />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        fireEvent.compositionStart(input);
        fireEvent.change(input, { target: { value: 'Col' } });
        expect(onSearch).not.toHaveBeenCalled();

        input.value = 'Colle';
        fireEvent.compositionEnd(input);
        expect(onSearch).toHaveBeenCalledWith('Colle');
        expect(screen.getByTestId('term').textContent).toBe('Colle');
    });

    it('never writes to the field when the page re-renders mid-typing', () => {
        render(<DepotSearch />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        fireEvent.change(input, { target: { value: 'C' } });
        // Le clavier a déjà ajouté une lettre que React n'a pas encore vue.
        input.value = 'Co';
        input.setSelectionRange(2, 2);
        const write = vi.spyOn(input, 'value', 'set');

        act(() => { screen.getByText('response').click(); });

        expect(write).not.toHaveBeenCalled();
        expect(input.value).toBe('Co');
        expect(input.selectionStart).toBe(2);
    });

    it('empties the field when the parent clears the filters', () => {
        render(<DepotSearch />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        fireEvent.change(input, { target: { value: 'Colle' } });
        act(() => { screen.getByText('clear filters').click(); });

        expect(input.value).toBe('');
    });

    it('empties the field and the term with its own clear button', () => {
        render(<DepotSearch />);
        const input = screen.getByRole('textbox') as HTMLInputElement;

        fireEvent.change(input, { target: { value: 'Colle' } });
        fireEvent.click(screen.getByRole('button', { name: 'Reset' }));

        expect(input.value).toBe('');
        expect(screen.getByTestId('term').textContent).toBe('');
    });
});
