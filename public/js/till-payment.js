// Paiement à la caisse : moyen, billets et pièces reçus, monnaie à rendre.
// Affichage et saisie seulement : l'envoi de la commande reste dans till.js.

import { CashReceived, changeBreakdown, describeBreakdown } from "./cash.js";
import { formatEuros } from "./money.js";

const $ = (id) => document.getElementById(id);

export class PaymentPanel {
  /**
   * offerBlocked : raison qui empêche « Offert » (retour de consigne, participation), ou null ;
   * articlesValue : valeur des articles au prix de vente, sans consigne.
   * @param {{total: () => number, offerBlocked: () => string|null, articlesValue: () => number, isSending: () => boolean, isRetry: () => boolean, onBack: () => void, onConfirm: () => void}} options
   */
  constructor(options) {
    this.options = options;
    this.view = $("till-pay");
    this.method = "cash";
    /** Moyens acceptés par cette caisse (réglage de la tablette). */
    this.methods = ["cash", "card", "mixed"];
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

  /** Moyens acceptés : les autres ne sont pas proposés. Menu ancien, sans ce réglage : ceux par défaut. */
  setMethods(methods) {
    this.methods = methods?.length ? methods : ["cash", "card", "mixed"];
    for (const button of this.view.querySelectorAll("[data-method]")) {
      button.hidden = !this.accepts(button.dataset.method);
    }
    // Espèces ou carte seule sur la ligne du haut : sur toute la largeur
    this.view.querySelector(".pay-methods").toggleAttribute("data-single-top", this.accepts("cash") !== this.accepts("card"));
    if (!this.accepts(this.method)) {
      this.change(() => {
        this.method = this.defaultMethod();
        this.received.clear();
      });
    }
  }

  accepts(method) {
    return this.methods.includes(method);
  }

  defaultMethod() {
    return this.accepts("cash") ? "cash" : this.methods[0];
  }

  open() {
    this.change(() => {
      this.method = this.defaultMethod();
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

  /** Espèces + carte : ce qui reste à passer au terminal, ou null tant que rien n'est reçu. */
  cardCents() {
    const amount = this.receivedCents();
    return this.method === "mixed" && amount !== null ? this.options.total() - amount : null;
  }

  /** Ce qui empêche de valider, expliqué dans la page, ou null. */
  problem() {
    const total = this.options.total();
    if (this.method === "offered") {
      return this.options.offerBlocked();
    }
    if (this.method === "card" || total <= 0) {
      return null;
    }
    const amount = this.receivedCents();
    if (this.method === "mixed") {
      if (amount === null) {
        return "Indiquez les espèces reçues : touchez les billets et pièces donnés par le client.";
      }
      return amount >= total ? "Les espèces couvrent tout le total : choisissez « Espèces »." : null;
    }
    if (amount === null) {
      return "Indiquez le montant reçu : touchez les billets et pièces donnés par le client, ou « Compte juste ».";
    }
    return amount < total ? `Il manque ${formatEuros(total - amount)} : complétez le montant reçu avant de valider.` : null;
  }

  confirmLabel(total) {
    if (this.options.isSending()) {
      return "Envoi…";
    }
    if (this.method === "offered") {
      return `${this.options.isRetry() ? "Réessayer" : "Valider"} · offert`;
    }
    const amount = total < 0 ? `rendre ${formatEuros(-total)}` : formatEuros(total);
    return `${this.options.isRetry() ? "Réessayer" : "Valider"} · ${amount}`;
  }

  render() {
    const total = this.options.total();
    // Une participation se paie toujours : « Offert » n'est même pas sélectionnable
    const offerBlocked = this.accepts("offered") ? this.options.offerBlocked() : null;
    if (offerBlocked && this.method === "offered") {
      this.method = this.defaultMethod();
      this.received.clear();
    }
    const offered = this.method === "offered";
    const refund = total <= 0 && !offered;
    const cash = this.method === "cash";
    const mixed = this.method === "mixed";
    const received = this.received;

    $("pay-total").textContent = offered ? "Offert" : refund ? `À rendre : ${formatEuros(-total)}` : formatEuros(total);
    $("pay-offered-help").hidden = !offered;
    $("pay-offered-value").textContent = offered ? formatEuros(this.options.articlesValue()) : "";
    for (const button of this.view.querySelectorAll("[data-method]")) {
      button.setAttribute("aria-pressed", String(button.dataset.method === this.method));
      // Un total nul ou négatif se règle en espèces
      button.disabled = (refund && button.dataset.method !== "cash") || (button.dataset.method === "offered" && offerBlocked !== null);
    }
    $("pay-offered-blocked").hidden = offerBlocked === null;
    $("pay-offered-blocked").textContent = offerBlocked ?? "";
    $("pay-cash").hidden = !(cash || mixed) || refund;
    // Espèces + carte : pas de « Compte juste », il n'y aurait rien à passer en carte
    this.view.querySelector("[data-exact]").hidden = mixed;
    $("pay-card-help").hidden = cash || mixed || offered;
    $("pay-refund-help").hidden = !refund;

    this.view.querySelector("[data-exact]").setAttribute("aria-pressed", String(received.exact));
    $("pay-received").hidden = received.isEmpty();
    $("pay-received-detail").textContent = received.isEmpty() ? "" : received.detail(total);
    $("pay-cash-help").hidden = !received.isEmpty() || mixed;
    $("pay-mixed-help").hidden = !received.isEmpty() || !mixed;

    const changeBox = $("pay-change");
    const card = mixed && !refund ? this.cardCents() : null;
    changeBox.classList.toggle("card-rest", card !== null);
    if (card !== null) {
      changeBox.hidden = false;
      changeBox.classList.toggle("short", card <= 0);
      $("pay-change-label").textContent = card > 0 ? "À passer en carte" : "Rien à passer en carte";
      $("pay-change-amount").textContent = formatEuros(Math.max(card, 0));
      $("pay-change-breakdown").textContent = card > 0 ? "Passez-le au terminal, puis validez ici une fois le paiement accepté." : "";
    }

    const amount = cash && !refund ? this.receivedCents() : null;
    const change = amount === null ? null : amount - total;
    if (card === null) {
      changeBox.hidden = change === null;
    }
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
