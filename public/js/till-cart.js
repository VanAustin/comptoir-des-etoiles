// Panier de la caisse : quantités, consigne et total, sans affichage.
// Le total calculé ici sert seulement à l'affichage : le serveur recalcule tout.

export const MAX_QUANTITY = 99;
export const MAX_LINES = 50;

export class Cart {
  constructor() {
    /** @type {Map<number, number>} quantité par identifiant d'article, dans l'ordre d'ajout */
    this.quantities = new Map();
    this.depositReturns = 0;
    /** Participation APE : nombre de personnes (prix lu sur l'événement) */
    this.participants = 0;
    /** @type {Map<number, number>} verres rapportés par article avec consigne (consigne non facturée) */
    this.glasses = new Map();
  }

  /** @returns {boolean} false si la limite est atteinte */
  add(productId) {
    const quantity = this.quantities.get(productId) ?? 0;
    if (quantity >= MAX_QUANTITY || (quantity === 0 && this.quantities.size >= MAX_LINES)) {
      return false;
    }
    this.quantities.set(productId, quantity + 1);
    return true;
  }

  remove(productId) {
    const quantity = (this.quantities.get(productId) ?? 0) - 1;
    if (quantity > 0) {
      this.quantities.set(productId, quantity);
    } else {
      this.quantities.delete(productId);
    }
    this.setGlasses(productId, this.glassesFor(productId));
  }

  /** Verres rapportés pour cet article : jamais plus que la quantité. */
  glassesFor(productId) {
    return Math.min(this.glasses.get(productId) ?? 0, this.quantities.get(productId) ?? 0);
  }

  setGlasses(productId, count) {
    const glasses = Math.max(0, Math.min(count, this.quantities.get(productId) ?? 0));
    if (glasses > 0) {
      this.glasses.set(productId, glasses);
    } else {
      this.glasses.delete(productId);
    }
  }

  /** « Verre rapporté » : une boisson de plus sans consigne. */
  bringGlass(productId) {
    this.setGlasses(productId, this.glassesFor(productId) + 1);
  }

  /** « Écocup » : une boisson de plus avec consigne. */
  takeCup(productId) {
    this.setGlasses(productId, this.glassesFor(productId) - 1);
  }

  changeReturns(delta) {
    this.depositReturns = Math.min(MAX_QUANTITY, Math.max(0, this.depositReturns + delta));
  }

  changeParticipants(delta) {
    this.participants = Math.min(MAX_QUANTITY, Math.max(0, this.participants + delta));
  }

  isEmpty() {
    return this.quantities.size === 0 && this.depositReturns === 0 && this.participants === 0;
  }

  clear() {
    this.quantities.clear();
    this.glasses.clear();
    this.depositReturns = 0;
    this.participants = 0;
  }

  /** Retire les articles qui ne sont plus au menu (menu rechargé). */
  keepOnly(menu) {
    for (const id of this.quantities.keys()) {
      if (!menu.byId.has(id)) {
        this.quantities.delete(id);
      }
    }
    // Pas de consigne, ou caisse sans espèces : rien à rendre
    if (menu.depositCents === 0 || (menu.paymentMethods && !menu.paymentMethods.includes("cash"))) {
      this.depositReturns = 0;
    }
    // Plus de participation, ou caisse qui ne l'encaisse plus
    if (menu.participationCents === 0 || !menu.takesParticipations) {
      this.participants = 0;
    }
    for (const id of this.glasses.keys()) {
      if (menu.depositCents === 0 || !menu.byId.get(id)?.hasDeposit) {
        this.glasses.delete(id);
      }
    }
  }

  /**
   * Lignes à afficher, avec les mêmes règles que le serveur :
   * une consigne par article « avec consigne » sauf verre rapporté, un retour négatif par gobelet rendu.
   */
  lines(menu) {
    const lines = [];
    let deposits = 0;
    if (this.participants > 0) {
      lines.push({ kind: "participation", label: "Participation APE", unitPriceCents: menu.participationCents, quantity: this.participants });
    }
    for (const [id, quantity] of this.quantities) {
      const product = menu.byId.get(id);
      const deposit = product.hasDeposit && menu.depositCents > 0;
      const glasses = deposit ? this.glassesFor(id) : 0;
      lines.push({ kind: "article", productId: id, label: product.name, unitPriceCents: product.priceCents, quantity, deposit, glasses });
      if (deposit) {
        deposits += quantity - glasses;
      }
    }
    if (menu.depositCents > 0 && deposits > 0) {
      lines.push({ kind: "consigne", label: "Consigne", unitPriceCents: menu.depositCents, quantity: deposits });
    }
    if (this.depositReturns > 0) {
      lines.push({ kind: "retour_consigne", label: "Retour de consigne", unitPriceCents: -menu.depositCents, quantity: this.depositReturns });
    }
    return lines.map((line) => ({ ...line, totalCents: line.unitPriceCents * line.quantity }));
  }

  total(menu) {
    return this.lines(menu).reduce((sum, line) => sum + line.totalCents, 0);
  }

  hasKitchenItem(menu) {
    return [...this.quantities.keys()].some((id) => menu.byId.get(id)?.goesToKitchen);
  }

  /** Participation APE dans le panier : elle se paie, jamais offerte. */
  hasParticipation() {
    return this.participants > 0;
  }

  /** Au moins un article remis au comptoir (boissons…), hors consigne. */
  hasCounterItem(menu) {
    return [...this.quantities.keys()].some((id) => !menu.byId.get(id)?.goesToKitchen);
  }

  /** Lignes envoyées au serveur : identifiants, quantités et verres rapportés, aucun prix. */
  payloadLines() {
    return [...this.quantities].map(([productId, quantity]) => {
      const glassesBrought = this.glassesFor(productId);
      return glassesBrought > 0 ? { productId, quantity, glassesBrought } : { productId, quantity };
    });
  }

  /**
   * Stock restant affiché, panier en cours déduit (information seulement :
   * un article épuisé reste vendable). null = non compté.
   * Composants d'une formule : [{productId, quantity}].
   */
  remainingStock(menu, product) {
    const used = new Map();
    const use = (id, quantity) => used.set(id, (used.get(id) ?? 0) + quantity);
    for (const [id, quantity] of this.quantities) {
      const sold = menu.byId.get(id);
      if (sold.components.length) {
        for (const part of sold.components) {
          use(part.productId, part.quantity * quantity);
        }
      } else {
        use(id, quantity);
      }
    }
    const left = (id) => {
      const stock = menu.byId.get(id)?.remainingStock;
      return stock === null || stock === undefined ? null : stock - (used.get(id) ?? 0);
    };
    if (!product.components.length) {
      return left(product.id);
    }
    // Nombre de formules encore possibles avec les articles comptés
    const possible = product.components
      .map((part) => ({ stock: left(part.productId), quantity: part.quantity }))
      .filter((part) => part.stock !== null)
      .map((part) => Math.floor(part.stock / part.quantity));
    return possible.length ? Math.min(...possible) : null;
  }
}

/** Menu reçu de GET /api/menu, avec un index par identifiant. */
export function indexMenu(data) {
  return {
    ...data,
    depositCents: data.event.depositCents,
    participationCents: data.event.participationCents ?? 0,
    byId: new Map(data.products.map((product) => [product.id, product])),
  };
}

/** UUID v4 ; crypto.getRandomValues fonctionne aussi hors HTTPS, contrairement à crypto.randomUUID. */
export function newUuid() {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = [...bytes].map((b) => b.toString(16).padStart(2, "0")).join("");
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}
