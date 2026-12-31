// Con Playwright y Chromium disponibles, ejecutar node tests/money_input.cjs.
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require('playwright');

async function test() {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        await page.setContent(`
            <form>
                <input type="number" name="amount" data-money min="0.01" max="1000000" step="0.01" required>
                <input type="number" name="balance" data-money value="-12345.60" step="0.01">
                <input type="number" name="quantity" value="2000">
                <input name="detail" value="Cuenta 1, Cuenta 2">
            </form>`);
        await page.addScriptTag({path: path.join(__dirname, '../assets/money-input.js')});
        const amount = page.locator('[name=amount]');
        const balance = page.locator('[name=balance]');
        const data = () => page.locator('form').evaluate(form => Object.fromEntries(new FormData(form)));
        const valid = () => amount.evaluate(input => input.checkValidity());

        assert.equal(await balance.inputValue(), '-12,345.60');
        await amount.pressSequentially('1234');
        assert.equal(await amount.inputValue(), '1,234');
        await amount.pressSequentially('56.');
        assert.equal(await amount.inputValue(), '123,456.');
        await amount.pressSequentially('70');
        assert.equal(await amount.inputValue(), '123,456.70');
        assert.deepEqual(await data(), {
            amount: '123456.70', balance: '-12345.60', quantity: '2000', detail: 'Cuenta 1, Cuenta 2',
        });
        assert.equal(await amount.inputValue(), '123,456.70');

        await amount.evaluate(input => input.setSelectionRange(4, 4));
        await amount.press('Backspace');
        assert.equal(await amount.inputValue(), '12,456.70');
        await amount.press('9');
        assert.equal(await amount.inputValue(), '129,456.70');
        await amount.evaluate(input => input.setSelectionRange(3, 3));
        await amount.press('Delete');
        assert.equal(await amount.inputValue(), '12,956.70');

        for (const value of ['', '0', '-1', '1,000,000.01', '12,34', '1,234.567', '12a34']) {
            await amount.fill(value);
            assert.equal(await valid(), false, 'Se aceptó el importe «' + value + '»');
        }
        await amount.fill('$ 1,000,000.00');
        assert.equal(await valid(), true);
        assert.equal((await data()).amount, '1000000.00');
        await balance.fill('-.05');
        assert.equal((await data()).balance, '-0.05');
        await balance.fill('');
        assert.equal((await data()).balance, '');
        await page.locator('form').evaluate(form => form.reset());
        assert.equal(await balance.inputValue(), '-12,345.60');
        console.log('money_input: ok');
    } finally {
        await browser.close();
    }
}

test().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
