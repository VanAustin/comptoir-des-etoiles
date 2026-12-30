// Grille de la caisse : onglets de catégories, puis les articles de chaque catégorie sur sa couleur.

import { el } from "./dom.js";
import { formatEuros } from "./money.js";
import { ALL, onSale, sections, stockLabel, tabs } from "./till-menu.js";

const $ = (id) => document.getElementById(id);

export class TillGrid {
  /** @param {{cart: Cart, onAdd: (id: number) => void}} options */
  constructor({ cart, onAdd }) {
    this.cart = cart;
    this.onAdd = onAdd;
    this.active = ALL;
  }

  render(menu) {
    const list = tabs(menu);
    if (!list.includes(this.active)) {
      this.active = ALL;
    }
    this.renderTabs(menu, list);
    $("till-empty-menu").hidden = onSale(menu).length > 0;
    $("till-grid").replaceChildren(...sections(menu, this.active).map((group) => this.section(menu, group)));
  }

  renderTabs(menu, list) {
    const container = $("till-cats");
    container.hidden = list.length <= 2;
    container.replaceChildren(
      ...list.map((name) =>
        el("button", {
          text: name,
          attrs: { type: "button", "aria-pressed": String(name === this.active) },
          on: { click: () => { this.active = name; this.render(menu); } },
        }),
      ),
    );
  }

  section(menu, { name, color, products }) {
    return el("section", { class: "grid-section", attrs: { "aria-label": name } }, [
      el("h3", { class: "grid-title", text: name }),
      el("div", { class: "grid" }, products.map((product) => this.button(menu, product, color))),
    ]);
  }

  button(menu, product, color) {
    const inCart = this.cart.quantities.get(product.id) ?? 0;
    const soldOut = product.soldOut === true;
    const stock = soldOut ? "Épuisé" : stockLabel(this.cart.remainingStock(menu, product));
    const price = formatEuros(product.priceCents);
    const label = [product.name, price, stock, inCart ? `${inCart} dans la commande` : null].filter(Boolean).join(", ");

    return el("button", {
      // Clé de couleur validée par le serveur (App\Menu\Categories::COLORS)
      class: `item${soldOut ? " soldout" : color ? ` cat-${color}` : ""}`,
      attrs: { type: "button", "aria-label": label, disabled: soldOut },
      on: { click: () => this.onAdd(product.id) },
    }, [
      el("span", { class: "nm", text: product.name }),
      el("span", { class: "foot" }, [
        el("span", { class: "pr num", text: price }),
        stock ? el("span", { class: "stk", text: stock }) : null,
      ]),
      inCart ? el("span", { class: "qty num", text: String(inCart), attrs: { "aria-hidden": "true" } }) : null,
    ]);
  }
}
