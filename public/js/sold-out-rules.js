// Bouton « Épuisé » : décisions en fonctions pures (tests/js/sold-out-rules.test.js).
// Une décision des bénévoles, sans rapport avec le stock calculé, qui reste une information.

/**
 * Articles que cette caisse peut marquer : ceux qu'elle vend, et ceux de ses formules (même règle
 * que le serveur, App\Controller\Api\ProductController). Jamais une formule : elle suit ses articles.
 */
export function markable(menu) {
  const inFormulas = new Set(
    menu.products.filter((product) => product.soldHere !== false).flatMap((product) => product.components.map((part) => part.productId)),
  );
  return menu.products.filter(
    (product) => product.components.length === 0
      && ((product.soldAlone !== false && product.soldHere !== false) || inFormulas.has(product.id)),
  );
}

/** Articles rangés par catégorie, dans l'ordre reçu. */
export function byCategory(products) {
  const groups = new Map();
  for (const product of products) {
    groups.set(product.category, [...(groups.get(product.category) ?? []), product]);
  }
  return [...groups].map(([name, items]) => ({ name, products: items }));
}

/** Réponse du serveur (tous les articles épuisés, formules comprises) appliquée à la liste affichée. */
export function applySoldOut(products, soldOutIds) {
  const ids = new Set(soldOutIds);
  for (const product of products) {
    product.soldOut = ids.has(product.id);
  }
}

/** Bouton de l'en-tête : « Épuisés », « Épuisés (2) ». */
export function buttonLabel(count) {
  return count > 0 ? `Épuisés (${count})` : "Épuisés";
}
