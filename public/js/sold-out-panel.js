// Liste « Épuisés » de la caisse et de la passe : un appui marque l'article épuisé, un autre le
// remet en vente. Rien n'est gardé sans réseau : les autres tablettes ne le sauraient pas.

import { apiFetch } from "./api.js";
import { el } from "./dom.js";
import { REQUEST_TIMEOUT_MS } from "./poll-rules.js";
import { byCategory } from "./sold-out-rules.js";

/** Un double appui ne doit pas marquer puis démarquer. */
const DOUBLE_TAP_MS = 400;

export class SoldOutPanel {
  /**
   * @param {{list: HTMLElement, error: HTMLElement, products: () => object[],
   *   onChange: (soldOutIds: number[]) => void, onFatal: (error: Error) => void}} options
   */
  constructor({ list, error, products, onChange, onFatal }) {
    this.list = list;
    this.error = error;
    this.products = products;
    this.handlers = { onChange, onFatal };
    /** Article en cours d'envoi. */
    this.pending = null;
    this.settledAt = -Infinity;
  }

  showError(message) {
    this.error.textContent = message;
    this.error.hidden = !message;
  }

  render() {
    const focused = this.list.contains(document.activeElement) ? document.activeElement.dataset.product : null;
    this.list.replaceChildren(...byCategory(this.products()).map(({ name, products }) =>
      el("section", { attrs: { "aria-label": name } }, [
        el("h3", { class: "soldout-title", text: name }),
        el("div", { class: "soldout-grid" }, products.map((product) => this.button(product))),
      ])));
    if (focused) {
      this.list.querySelector(`[data-product="${focused}"]`)?.focus();
    }
  }

  button(product) {
    return el("button", {
      class: "soldout-item",
      attrs: { type: "button", "aria-pressed": String(product.soldOut === true), "aria-busy": String(this.pending === product.id), "data-product": product.id },
      on: { click: () => this.toggle(product) },
    }, [
      el("span", { class: "nm", text: product.name }),
      el("span", { class: "state", text: this.pending === product.id ? "Envoi…" : product.soldOut ? "Épuisé" : "En vente" }),
    ]);
  }

  async toggle(product) {
    if (this.pending !== null || performance.now() - this.settledAt < DOUBLE_TAP_MS) {
      return;
    }
    const soldOut = product.soldOut !== true;
    this.pending = product.id;
    this.showError("");
    this.render();
    try {
      const { soldOutIds } = await apiFetch(`/api/products/${product.id}/sold-out`, { method: "POST", body: { soldOut }, timeout: REQUEST_TIMEOUT_MS });
      this.handlers.onChange(soldOutIds);
    } catch (error) {
      if (error.status === 401 || error.status === 403) {
        this.handlers.onFatal(error);
        return;
      }
      this.showError(error.status
        ? error.message
        : `« ${product.name} » n'a pas été ${soldOut ? "marqué épuisé" : "remis en vente"} : pas de connexion au serveur. Prévenez les caisses de vive voix, puis réessayez.`);
    } finally {
      this.pending = null;
      this.settledAt = performance.now();
      this.render();
    }
  }
}
