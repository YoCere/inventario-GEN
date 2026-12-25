import flatpickr from "flatpickr";
import { Spanish } from "flatpickr/dist/l10n/es.js";

/**
 * Calendario de rango del Inicio. Se crea al abrirlo por primera vez (no carga
 * nada si nadie lo usa). Al marcar el segundo día manda las dos fechas juntas a
 * Livewire (Dashboard::applyCustomRange), así hay un solo viaje al servidor.
 */
document.addEventListener("alpine:init", () => {
    window.Alpine.data("dashboardRangePicker", ({ maxDate, start, end }) => ({
        open: false,
        fp: null,
        hint: "Toca el día de inicio y luego el día final.",

        toggle() {
            this.open ? this.close() : this.show();
        },

        show() {
            this.open = true;
            this.$nextTick(() => {
                if (!this.fp) this.mount();
            });
        },

        close() {
            this.open = false;
        },

        mount() {
            this.fp = flatpickr(this.$refs.calendar, {
                inline: true,
                mode: "range",
                locale: Spanish,
                dateFormat: "Y-m-d",
                maxDate,
                defaultDate: start && end ? [start, end] : [],
                showMonths: window.matchMedia("(min-width: 640px)").matches ? 2 : 1,
                onChange: (dates, _str, fp) => {
                    if (dates.length === 1) {
                        this.hint = "Ahora toca el día final.";
                        return;
                    }
                    if (dates.length === 2) {
                        this.hint = "Toca el día de inicio y luego el día final.";
                        const [from, to] = dates.map((d) => fp.formatDate(d, "Y-m-d"));
                        this.$wire.applyCustomRange(from, to);
                        this.close();
                    }
                },
            });
        },
    }));
});
