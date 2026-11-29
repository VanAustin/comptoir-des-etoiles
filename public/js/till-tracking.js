// Suivi des commandes à la caisse, en lecture seule : résumé permanent dans l'en-tête (toutes
// les caisses), panneau avec les commandes de cette caisse seulement, toutes étapes, pour répondre
// à un client (« où en est ma B12 ? »). La caisse ne change jamais l'état d'une commande :
// seule la passe (tablette cuisine) touche « Prête », puis « Partie » ou « Remise au client ».

import { el } from "./dom.js";
import { isOpen, sortLive } from "./live-rules.js";
import { isLate, minutesSince, shortTime, stage, statusClass, statusLabel } from "./order-status.js";
import { Lane, Poller } from "./poller.js";
import { matchesTracking } from "./table-rules.js";

const $ = (id) => document.getElementById(id);

export class TillTracking {
  /**
   * @param {{onOpen: () => void, onClose: () => void, onFatal: (error: ApiError) => void, lane?: Lane}} handlers
   *   lane : partagée avec le menu de la caisse, jamais deux requêtes à la fois
   */
  constructor({ onOpen, onClose, onFatal, lane = new Lane() }) {
    this.orders = [];
    this.mine = [];
    this.clockOffset = 0;
    this.loaded = false;
    /** Service à table : filtre « À table » proposé, et activé ou non. */
    this.tableService = false;
    this.tableOnly = false;
    this.handlers = { onClose, onFatal };

    this.poller = new Poller("/api/till/orders", {
      kind: "tracking",
      lane,
      onData: (data) => this.receive(data),
      onSuccess: ({ clockOffset }) => {
        // Temps d'attente sur l'heure du serveur (en-tête Date), pas sur celle de la tablette
        if (clockOffset !== null) {
          this.clockOffset = clockOffset;
        }
        $("track-offline").hidden = true;
      },
      onError: () => { $("track-offline").hidden = false; },
      onFatal: (error) => this.handlers.onFatal(error),
    });

    $("till-track").addEventListener("click", () => {
      onOpen();
      this.render();
      this.poller.poll();
    });
    $("track-close").addEventListener("click", () => onClose());
    $("track-search").addEventListener("input", () => this.render());
    $("track-table-filter").addEventListener("click", () => {
      this.tableOnly = !this.tableOnly;
      this.render();
    });
    // Temps d'attente à jour même quand rien ne change
    setInterval(() => this.render(), 15000);
  }

  /** Pas de suivi pour un événement sans cuisine : tout est servi au comptoir. */
  setEnabled(enabled) {
    if (enabled === this.poller.running) {
      return;
    }
    $("till-track").hidden = !enabled;
    if (enabled) {
      this.poller.start();
      return;
    }
    this.poller.stop();
    if (!$("till-track-view").hidden) {
      this.handlers.onClose();
    }
  }

  /** Filtre « À table » : proposé avec le service à table (Loto). */
  setTableService(enabled) {
    this.tableService = enabled;
    if (!enabled) {
      this.tableOnly = false;
    }
    this.render();
  }

  /** Après un encaissement : la nouvelle commande apparaît tout de suite. */
  refresh() {
    this.poller.poll();
  }

  /** Commandes en cuisine encore à préparer, hors celle du client qui vient de commander. */
  waitingInKitchen(exceptUuid) {
    if (!this.loaded) {
      return null;
    }
    return this.orders.filter((o) => stage(o.status) === "new" && o.uuid !== exceptUuid).length;
  }

  receive(data) {
    this.orders = data.orders;
    /** Commandes de cette caisse, toutes étapes (panneau). */
    this.mine = data.mine ?? [];
    this.loaded = true;
    this.render();
  }

  now() {
    return Date.now() + this.clockOffset;
  }

  minutesSince(date) {
    return minutesSince(date, this.now());
  }

  // --- Affichage ---

  render() {
    this.renderSummary();
    if (!$("till-track-view").hidden) {
      this.renderPanel();
    }
  }

  renderSummary() {
    const ready = this.orders.filter((o) => o.status === "ready");
    const kitchen = this.orders.filter((o) => stage(o.status) === "new");
    const oldest = kitchen.length ? Math.max(...kitchen.map((o) => this.minutesSince(o.createdAt))) : 0;

    const parts = ["Suivi"];
    if (ready.length) {
      parts.push(`${ready.length} prête${ready.length > 1 ? "s" : ""}`);
    }
    parts.push(kitchen.length ? `${kitchen.length} en cuisine · ${oldest} min` : "rien en cuisine");
    const button = $("till-track");
    button.textContent = parts.join(" · ");
    button.classList.toggle("late", kitchen.some((o) => isLate(o, this.now())));
    button.classList.toggle("has-ready", ready.length > 0);
  }

  renderPanel() {
    const search = $("track-search").value.toUpperCase().replace(/\s/g, "");
    // Commandes à table encore en cours : le filtre reste proposé si le réglage a été décoché
    const filter = $("track-table-filter");
    filter.hidden = !this.tableService && !this.mine.some((o) => o.tableNumber != null);
    filter.setAttribute("aria-pressed", this.tableOnly && !filter.hidden ? "true" : "false");
    const tableOnly = this.tableOnly && !filter.hidden;
    // En cours d'abord (la plus ancienne en tête), puis les terminées (la plus récente en tête)
    const visible = sortLive(this.mine.filter((o) => matchesTracking(o, { search, tableOnly })));

    $("track-list").replaceChildren(...visible.map((o) => this.row(o)));
    $("track-none").hidden = visible.length > 0;
    $("track-none").textContent = search
      ? `Aucune commande de cette caisse ne correspond à « ${search} »${tableOnly ? " parmi celles à table" : ""}.`
      : tableOnly ? "Aucune commande à table sur cette caisse." : "Aucune commande sur cette caisse pour l'instant.";
  }

  row(order) {
    const open = isOpen(order);
    const ready = order.status === "ready";
    const minutes = this.minutesSince(ready ? order.updatedAt : order.createdAt);
    const late = isLate(order, this.now());
    // En cours : attente ; terminée : heure du départ, de la remise ou de l'annulation
    let time = `commandée à ${shortTime(order.createdAt)}`;
    if (open) {
      time = ready ? `prête depuis ${minutes} min` : `${minutes} min`;
    } else if (order.status === "served" && order.tableNumber == null) {
      time = `à ${shortTime(order.updatedAt)}`;
    }

    return el("li", { class: ["track-row", statusClass(order.status), late ? "late" : ""].filter(Boolean).join(" ") }, [
      el("span", { class: "track-number", text: order.displayNumber }),
      el("span", { class: `pill ${statusClass(order.status)}`, text: statusLabel(order) }),
      el("span", { class: "track-time num", text: time }),
      late ? el("span", { class: "track-late", text: "En retard" }) : null,
      // À table, le libellé « Partie · table 304 · 20 h 14 » donne déjà la table
      order.tableNumber != null && order.status !== "served" ? el("span", { class: "tag tag-table", text: `Table ${order.tableNumber}` }) : null,
    ]);
  }
}
