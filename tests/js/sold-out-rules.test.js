// Bouton « Épuisé » (public/js/sold-out-rules.js).
// Lancement : docker compose run --rm jstest

import { test } from "node:test";
import assert from "node:assert/strict";
import { applySoldOut, buttonLabel, byCategory, markable } from "../../public/js/sold-out-rules.js";

const menu = {
  products: [
    { id: 1, name: "Croque", category: "Salé", components: [], soldHere: true, soldAlone: true },
    { id: 2, name: "Saucisse", category: "Composants", components: [], soldHere: false, soldAlone: false },
    { id: 3, name: "Carton", category: "Cartons du loto", components: [], soldHere: false, soldAlone: true },
    { id: 4, name: "Menu Saucisse", category: "Salé", components: [{ productId: 2, quantity: 1 }], soldHere: true, soldAlone: true },
    { id: 5, name: "Lot de cartons", category: "Cartons du loto", components: [{ productId: 3, quantity: 6 }], soldHere: false, soldAlone: true },
  ],
};

test("une caisse marque ce qu'elle vend et les articles de ses formules, jamais une formule", () => {
  assert.deepEqual(markable(menu).map((p) => p.name), ["Croque", "Saucisse"]);
});

test("rangés par catégorie, dans l'ordre reçu", () => {
  assert.deepEqual(byCategory(markable(menu)).map((g) => [g.name, g.products.length]), [["Salé", 1], ["Composants", 1]]);
});

test("la réponse du serveur fait foi, formules comprises", () => {
  const products = [{ id: 1, soldOut: true }, { id: 2 }, { id: 4, soldOut: false }];
  applySoldOut(products, [2, 4]);
  assert.deepEqual(products.map((p) => p.soldOut), [false, true, true]);
});

test("nombre d'articles épuisés sur le bouton", () => {
  assert.equal(buttonLabel(0), "Épuisés");
  assert.equal(buttonLabel(2), "Épuisés (2)");
});
