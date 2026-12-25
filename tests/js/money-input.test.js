// node --test tests/js/money-input.test.js
import { test } from "node:test";
import assert from "node:assert/strict";
import { parseMoneyToCents, centsToDisplay } from "../../resources/js/money-input.js";

const casos = [
    ["5", 500],
    ["", null],
    [".", null],
    [",", null],
    ["Bs", null],
    ["12.5", 1250],
    ["12,5", 1250],
    ["12.50", 1250],
    ["12,50", 1250],
    ["0.05", 5],
    ["0,5", 50],
    [".5", 50],
    ["12.", 1200],
    ["12,", 1200],
    ["Bs 1.234,50", 123450],
    ["1,234.50", 123450],
    ["1.234.567,8", 123456780],
    ["5.000", 500000],
    ["5,000", 500000],
    ["1.2345", 123],
    ["1.235", 123500],
    ["1.2350", 124],
    ["9.999", 999900],
    ["0.995", 99500],
    ["0.9951", 100],
    ["-5", 500],
    [" 7 ", 700],
];

for (const [entrada, esperado] of casos) {
    test(`parseMoneyToCents(${JSON.stringify(entrada)}) = ${esperado}`, () => {
        assert.equal(parseMoneyToCents(entrada), esperado);
    });
}

test("null/undefined no rompen", () => {
    assert.equal(parseMoneyToCents(null), null);
    assert.equal(parseMoneyToCents(undefined), null);
});

test("centsToDisplay", () => {
    assert.equal(centsToDisplay(500), "5.00");
    assert.equal(centsToDisplay(5), "0.05");
    assert.equal(centsToDisplay(123450), "1234.50");
    assert.equal(centsToDisplay("1500"), "15.00");
    assert.equal(centsToDisplay(0), "0.00");
    assert.equal(centsToDisplay(null), "");
    assert.equal(centsToDisplay(""), "");
    assert.equal(centsToDisplay(undefined), "");
});

test("ida y vuelta: lo formateado se vuelve a leer igual", () => {
    for (const c of [0, 1, 5, 99, 100, 1250, 123450, 999999]) {
        assert.equal(parseMoneyToCents(centsToDisplay(c)), c);
    }
});
