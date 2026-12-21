// Paiement à la caisse : moyen, billets et pièces reçus, monnaie à rendre.
// Affichage et saisie seulement : l'envoi de la commande reste dans till.js.

import { CashReceived, changeBreakdown, describeBreakdown } from "./cash.js";
import { formatEuros } from "./money.js";

const $ = (id) => document.getElementById(id);

export class PaymentPanel {
  /**
   * @param {{total: () => number, isSending: () => boolean, isRetry: () => boolean, onBack: () => void, onConfirm: () => void}} options
   */
  constructor(options) {
    this.options = options;
    this.view = $("till-pay");
    this.method = "cash";
    this.received = new CashReceived();

    for (const button of this.view.querySelectorAll("[data-method]")) {
      button.addEventListener("click", () => this.change(() => {
        this.method = button.dataset.method;
        this.received.clear();
      }));
    }
    this.view.querySelector("[data-exact]").addEventListener("click", () => this.change(() => this.received.setExact()));
    for (const button of this.view.querySelectorAll(".cash button[data-cents]")) {
      button.addEventListener("click", () => {
        const added = this.received.add(Number(button.dataset.cents));
        this.showError(added ? "" : "Montant reçu trop élevé : 1 000 € au plus. Touchez « Effacer » pour recommencer.");
        this.render();
      });
    }
    $("pay-clear").addEventListener("click", () => this.change(() => this.received.clear()));
    $("pay-back").addEventListener("click", () => {
      if (!options.isSending()) {
        options.onBack();
      }
    });
    $("pay-confirm").addEventListener("click", () => {
      const problem = this.problem();
      if (problem) {
        this.showError(problem);
        return;
      }
      options.onConfirm();
    });
  }

  open() {
    this.change(() => {
      this.method = "cash";
      this.received.clear();
    });
  }

  change(action) {
    action();
    this.showError("");
    this.render();
  }

  showError(message) {
    $("pay-error").textContent = message;
    $("pay-error").hidden = !message;
  }

  /** Montant reçu en espèces ; un retour de consigne seul (total nul ou négatif) n'attend rien. */
  receivedCents() {
    const total = this.options.total();
    return total <= 0 ? 0 : this.received.amount(total);
  }

  /** Ce qui empêche de valider, expliqué dans la page, ou null. */
  problem() {
    const total = this.options.total();
    if (this.method !== "cash" || total <= 0) {
      return null;
    }
    const amount = this.receivedCents();
    if (amount === null) {
      return "Indiquez le montant reçu : touchez les billets et pièces donnés par le client, ou « Compte juste ».";
    }
    return amount < total ? `Il manque ${formatEuros(total - amount)} : complétez le montant reçu avant de valider.` : null;
  }

  confirmLabel(total) {
    if (this.options.isSending()) {
      return "Envoi…";
    }
    const amount = total < 0 ? `rendre ${formatEuros(-total)}` : formatEuros(total);
    return `${this.options.isRetry() ? "Réessayer" : "Valider"} · ${amount}`;
  }

  render() {
    const total = this.options.total();
    const refund = total <= 0;
    const cash = this.method === "cash";
    const received = this.received;

    $("pay-total").textContent = refund ? `À rendre : ${formatEuros(-total)}` : formatEuros(total);
    for (const button of this.view.querySelectorAll("[data-method]")) {
      button.setAttribute("aria-pressed", String(button.dataset.method === this.method));
      // Un total nul ou négatif se règle en espèces
      button.disabled = refund && button.dataset.method === "card";
    }
    $("pay-cash").hidden = !cash || refund;
    $("pay-card-help").hidden = cash;
    $("pay-refund-help").hidden = !refund;

    this.view.querySelector("[data-exact]").setAttribute("aria-pressed", String(received.exact));
    $("pay-received").hidden = received.isEmpty();
    $("pay-received-detail").textContent = received.isEmpty() ? "" : received.detail(total);
    $("pay-cash-help").hidden = !received.isEmpty();

    const amount = cash && !refund ? this.receivedCents() : null;
    const change = amount === null ? null : amount - total;
    const changeBox = $("pay-change");
    changeBox.hidden = change === null;
    if (change !== null) {
      changeBox.classList.toggle("short", change < 0);
      $("pay-change-label").textContent = change < 0 ? "Il manque" : "À rendre";
      $("pay-change-amount").textContent = formatEuros(Math.abs(change));
      $("pay-change-breakdown").textContent = change > 0 ? describeBreakdown(changeBreakdown(change)) : "";
    }

    // Toujours actif : un montant insuffisant est expliqué dans la page au moment de valider
    $("pay-confirm").textContent = this.confirmLabel(total);
    $("pay-confirm").disabled = this.options.isSending();
  }
}
