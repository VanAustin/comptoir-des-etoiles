// Fin de commande : numéro en grand et monnaie à rendre, à la place du panier. La grille reste
// libre : toucher un article commence la commande suivante, et le numéro et la monnaie du client
// précédent restent rappelés au-dessus du nouveau panier.

import { formatEuros } from "./money.js";

const $ = (id) => document.getElementById(id);
const DIRECT_SALE_DELAY = 2000;

export class DonePanel {
  /** @param {{onNext: () => void}} options */
  constructor({ onNext }) {
    this.onNext = onNext;
    this.timer = null;
    $("done-next").addEventListener("click", () => this.next());
  }

  /**
   * @param {{lede: string, number: string, help: string, table: string|null, queue: string|null,
   *   change: {label: string, cents: number, breakdown: string}|null, directSale: boolean}} order
   */
  open({ lede, number, help, table, queue, change, directSale }) {
    // Vente directe (cartons, jetons…) : pas de numéro à annoncer
    $("done-lede").textContent = directSale ? "Vente enregistrée" : lede;
    $("done-number").textContent = number;
    $("done-number").hidden = directSale;
    if (directSale) {
      $("done-help").textContent = change ? "Rendez la monnaie, puis touchez « Commande suivante »." : "Retour à la commande dans un instant.";
    } else {
      $("done-help").textContent = help;
    }
    $("done-table").textContent = table ?? "";
    $("done-table").hidden = table === null;
    $("done-queue").textContent = queue ?? "";
    $("done-queue").hidden = directSale || queue === null;
    $("done-change").hidden = change === null;
    if (change) {
      $("done-change-label").textContent = change.label;
      $("done-change-amount").textContent = formatEuros(change.cents);
      $("done-change-breakdown").textContent = change.breakdown;
    }

    const reminder = [directSale ? null : number, change ? `à rendre ${formatEuros(change.cents)}` : null].filter(Boolean).join(" · ");
    $("till-last-text").textContent = reminder;
    $("till-last").hidden = reminder === "";

    clearTimeout(this.timer);
    this.timer = directSale && !change ? setTimeout(() => this.next(), DIRECT_SALE_DELAY) : null;
  }

  /** Bouton, fin du délai, ou article touché dans la grille. */
  next() {
    clearTimeout(this.timer);
    this.timer = null;
    this.onNext();
  }

  /** Le client suivant paie : le rappel du précédent n'a plus lieu d'être. */
  forgetLast() {
    $("till-last").hidden = true;
  }
}
