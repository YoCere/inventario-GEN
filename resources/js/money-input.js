// Parseo y formato de montos para <x-currency-input>. Funciones puras para poder
// probarlas con `node --test tests/js/money-input.test.js` sin dependencias.
//
// Regla del separador decimal (punto o coma, lo que el usuario prefiera):
//   - Se mira el ÚLTIMO punto o coma.
//   - Si después vienen exactamente 3 dígitos, es separador de miles ("5.000" = 5000).
//   - Si no, es el decimal ("12,5" = 12.50, "1.234,50" = 1234.50, "1,234.50" = 1234.50).
//   - Todos los demás puntos/comas se ignoran (miles).
//   - Más de 2 decimales se redondean al centavo ("1.2345" = 1.23).
// Cualquier otro carácter ("Bs", espacios, signo menos) se descarta.

/** Texto escrito → centavos (entero). Sin dígitos → null. */
export function parseMoneyToCents(value) {
    const s = String(value ?? "").replace(/[^0-9.,]/g, "");
    if (!/[0-9]/.test(s)) return null;

    const last = Math.max(s.lastIndexOf("."), s.lastIndexOf(","));
    const tail = last === -1 ? "" : s.slice(last + 1);
    const isDecimal = last !== -1 && tail.length !== 3;

    const intPart = (isDecimal ? s.slice(0, last) : s).replace(/[.,]/g, "") || "0";
    const decPart = isDecimal ? tail : "";

    // Aritmética entera: nada de parseFloat (0.1 + 0.2 y compañía).
    let cents = Number(intPart) * 100 + Number((decPart + "00").slice(0, 2));
    if (decPart.length > 2 && Number(decPart[2]) >= 5) cents += 1;
    return cents;
}

/** Centavos → texto con 2 decimales y punto ("1500" → "15.00"). Vacío → "". */
export function centsToDisplay(cents) {
    if (cents === null || cents === undefined || cents === "") return "";
    const n = parseInt(cents, 10) || 0;
    const abs = Math.abs(n);
    return (n < 0 ? "-" : "") + Math.floor(abs / 100) + "." + String(abs % 100).padStart(2, "0");
}
