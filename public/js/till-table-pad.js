// Pavé numérique du service à table (Loto) : saisie du numéro du chevalet.

import { eraseDigit, parseTable, pressDigit } from "./table-rules.js";

const $ = (id) => document.getElementById(id);

export class TablePad {
  /** @param {{onClose: (table?: number|null) => void}} options  sans argument : « Retour », rien ne change */
  constructor({ onClose }) {
    this.view = $("till-table-view");
    this.entry = "";
    this.onClose = onClose;

    for (const key of this.view.querySelectorAll("[data-digit]")) {
      key.addEventListener("click", () => this.type((entry) => pressDigit(entry, key.dataset.digit)));
    }
    $("table-erase").addEventListener("click", () => this.type(eraseDigit));
    $("table-none").addEventListener("click", () => onClose(null));
    $("table-back").addEventListener("click", () => onClose());
    $("table-ok").addEventListener("click", () => this.validate());
    document.addEventListener("keydown", (event) => this.onKey(event));
  }

  open(table) {
    this.entry = table === null ? "" : String(table);
    this.render();
  }

  render() {
    $("table-entry").textContent = this.entry || "—";
    $("table-ok").disabled = parseTable(this.entry) === null;
  }

  type(action) {
    this.entry = action(this.entry);
    this.render();
  }

  validate() {
    const table = parseTable(this.entry);
    if (table !== null) {
      this.onClose(table);
    }
  }

  /** Clavier physique (essais sur ordinateur) : chiffres, retour arrière, Entrée, Échap. */
  onKey(event) {
    if (this.view.offsetParent === null || event.altKey || event.ctrlKey || event.metaKey) {
      return;
    }
    if (/^[0-9]$/.test(event.key)) {
      this.type((entry) => pressDigit(entry, event.key));
    } else if (event.key === "Backspace") {
      this.type(eraseDigit);
    } else if (event.key === "Enter" && parseTable(this.entry) !== null && event.target === document.body) {
      this.validate();
    } else if (event.key === "Escape") {
      this.onClose();
    } else {
      return;
    }
    event.preventDefault();
  }
}
