// Colonne « À remettre au comptoir » de la caisse : après l'encaissement, les boissons et autres
// articles hors cuisine restent affichés jusqu'à « Donné ». L'état de la commande ne change pas :
// seule la passe la fait avancer. Règles dans handover-rules.js ; affichage et envoi ici.

import { apiFetch, ApiError } from "./api.js";
import { isEventClosed } from "./entry-rules.js";
import { getHandover, saveHandover } from "./device-store.js";
import { el } from "./dom.js";
import { addOrder, afterSend, countToHandOver, emptyState, give, receive, toSend, undo, UNDO_MS, visible } from "./handover-rules.js";
import { sameOwner, SEND_TIMEOUT_MS } from "./outbox-rules.js";

const $ = (id) => document.getElementById(id);
/** Une commande vient de quitter la liste, les suivantes remontent : un appui en cours viserait la mauvaise. */
const MOVED_MS = 400;

export class TillHandover {
  /** @param {{isQueued: (uuid: string) => boolean}} options */
  constructor({ isQueued }) {
    this.isQueued = isQueued;
    this.state = emptyState();
    this.owner = null;
    this.enabled = false;
    this.sending = false;
    this.shown = "";
    this.order = [];
    this.movedAt = -Infinity;
    this.timer = null;

    $("handover-toggle").addEventListener("click", () => this.toggle(!$("till-handover").classList.contains("open")));
    $("handover-close").addEventListener("click", () => this.close());
  }

  /** Liste et appuis gardés dans la tablette, s'ils viennent du même jumelage. */
  async start(owner) {
    this.owner = owner;
    const saved = await getHandover().catch(() => null);
    if (saved && sameOwner(saved.owner, owner)) {
      this.state = saved.state;
    }
    this.render();
    this.wakeUp();
  }

  setEnabled(enabled) {
    this.enabled = enabled;
    $("till-main").classList.toggle("with-handover", enabled);
    $("till-handover").hidden = !enabled;
    if (!enabled) {
      this.close();
    }
    this.render();
  }

  toggle(open) {
    $("till-handover").classList.toggle("open", open);
    $("handover-toggle").setAttribute("aria-expanded", String(open));
    this.render();
  }

  close() {
    if ($("till-handover").classList.contains("open")) {
      this.toggle(false);
    }
  }

  add(order) {
    if (this.enabled) {
      this.update(addOrder(this.state, order));
    }
  }

  receive(data) {
    // Serveur pas encore à jour : la liste de la tablette fait foi
    if (data.toHandOver) {
      this.update(receive(this.state, data.toHandOver, (data.mine ?? []).map((o) => o.displayNumber)));
    }
  }

  update(state) {
    this.state = state;
    saveHandover({ owner: this.owner, state }).catch(() => {});
    this.render();
  }

  give(uuid) {
    this.update(give(this.state, uuid, Date.now()));
    this.wakeUp();
  }

  /** Fin du délai d'annulation : la commande quitte la colonne et l'appui part. */
  wakeUp() {
    clearTimeout(this.timer);
    this.timer = setTimeout(() => {
      this.render();
      this.flush();
      if (visible(this.state, Date.now()).some((o) => o.given)) {
        this.wakeUp();
      }
    }, UNDO_MS / 10);
  }

  /** Aussi appelé à chaque réponse du serveur au suivi : un appui fait hors ligne part au retour du réseau. */
  async flush() {
    if (this.sending) {
      return;
    }
    this.sending = true;
    try {
      for (const uuid of toSend(this.state, Date.now(), this.isQueued)) {
        let status = 200;
        try {
          await apiFetch(`/api/till/orders/${uuid}/given`, { method: "POST", timeout: SEND_TIMEOUT_MS });
        } catch (error) {
          // Événement pas actif : l'appui repartira à l'ouverture
          status = error instanceof ApiError && !isEventClosed(error) ? error.status : 0;
        }
        const next = afterSend(this.state, uuid, status);
        if (next === this.state) {
          break; // Pas de réponse utile : renvoyé à la prochaine réponse du suivi
        }
        this.update(next);
      }
    } finally {
      this.sending = false;
    }
  }

  // --- Affichage ---

  render() {
    const count = countToHandOver(this.state);
    const toggle = $("handover-toggle");
    toggle.textContent = `À remettre (${count})`;
    toggle.hidden = !this.enabled || (count === 0 && toggle.getAttribute("aria-expanded") !== "true");

    const orders = visible(this.state, Date.now());
    // Rien de changé : la liste n'est pas redessinée, pour ne jamais perdre un appui
    const signature = JSON.stringify(orders);
    if (signature === this.shown) {
      return;
    }
    this.shown = signature;
    const ids = orders.map((o) => o.uuid);
    if (this.order.some((uuid, i) => ids[i] !== uuid)) {
      this.movedAt = performance.now();
    }
    this.order = ids;
    $("handover-none").hidden = orders.length > 0;
    $("handover-list").replaceChildren(...orders.map((order) => this.card(order)));
  }

  card(order) {
    const act = (action) => () => {
      if (performance.now() - this.movedAt > MOVED_MS) {
        action();
      }
    };
    return el("li", { class: order.given ? "handover-order given" : "handover-order" }, [
      el("div", { class: "handover-title" }, [
        el("span", { class: "handover-number", text: order.displayNumber }),
        el("span", { class: "handover-place", text: order.given ? "Donné" : order.tableNumber ? `Table ${order.tableNumber}` : "Comptoir" }),
      ]),
      el("ul", { class: "handover-items" }, order.lines.map((line) => el("li", { text: `${line.quantity} × ${line.label}` }))),
      order.given
        ? el("button", { class: "btn btn-small", text: "Annuler", attrs: { type: "button", "aria-label": `Annuler « Donné » pour ${order.displayNumber}` }, on: { click: act(() => this.update(undo(this.state, order.uuid, Date.now()))) } })
        : el("button", { class: "btn btn-small", text: "Donné", attrs: { type: "button", "aria-label": `${order.displayNumber} : donné au client` }, on: { click: act(() => this.give(order.uuid)) } }),
    ]);
  }
}
