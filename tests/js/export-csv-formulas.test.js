import {afterEach, describe, expect, it, vi} from 'vitest';

/**
 * Every CSV writer neutralises a cell a spreadsheet would run as a formula (product titles are
 * staff-editable), so a caller that forgets csvSafe still writes a safe file.
 */

import {exportCSV, exportCSVWithColumns} from '@/utils/Export';

const captured = async (write) => {
    let blob = null;
    vi.stubGlobal('document', {createElement: () => ({click: () => {}})});
    vi.stubGlobal('window', {addEventListener: () => {}, removeEventListener: () => {}});
    vi.spyOn(URL, 'createObjectURL').mockImplementation((value) => {
        blob = value;
        return 'blob:test';
    });
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});

    await write();

    return (await blob.text()).replace(/^\uFEFF/, '').split('\n');
};

describe('CSV writers neutralise formulas', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('exportCSVWithColumns, with no formatter from the caller', async () => {
        const lines = await captured(() => exportCSVWithColumns(
            [{product: '=1+1', variant: '@x', units: 3, net: '-12.50'}],
            [
                {header: '=evil', accessor: 'product'},
                {header: 'Variant', accessor: 'variant'},
                {header: 'Units', accessor: 'units'},
                {header: 'Net', accessor: 'net'},
            ],
            'test.csv'
        ));

        expect(lines).toEqual(["'=evil,Variant,Units,Net", "'=1+1,'@x,3,-12.50"]);
    });

    it('exportCSVWithColumns keeps a carriage return inside its cell', async () => {
        const lines = await captured(() => exportCSVWithColumns(
            [{product: '\r=1+1', variant: 'Hoodie\r@cmd', units: 3}],
            [
                {header: 'Product', accessor: 'product'},
                {header: 'Variant', accessor: 'variant'},
                {header: 'Units', accessor: 'units'},
            ],
            'test.csv'
        ));

        expect(lines).toEqual(['Product,Variant,Units', '"\'\r=1+1","Hoodie\r@cmd",3']);
    });

    it('exportCSV, the writer behind ExportReport', async () => {
        const lines = await captured(() => exportCSV([{'=evil': '=1+1', variant: '@x', units: 3}], 'test.csv'));

        expect(lines).toEqual(["'=Evil,Variant,Units", '"\'=1+1","\'@x",3']);
    });
});
