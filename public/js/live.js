// Page « En direct » de l'administration : toutes les commandes de l'événement actif, pour
// le ou la responsable, sur un téléphone. Lecture seule : aucun bouton ne change une commande.
// Même interrogation que la cuisine (toutes les 3 secondes, ETag et 304), avec la session.

import { el } from "./dom.js";
import { countByStage, isOpen, matchesSearch, sortLive, waitText } from "./live-rules.js";
import { isLate, shortTime, statusClass, statusLabel } from "./order-status.js";
import { Poller } from "./poller.js";

const $ = (id) => document.getElementById(id);

let orders = [];
let loaded = false;
/** Écart entre l'heure du serveur et celle du téléphone, en millisecondes. */
let clockOffset = 0;

const poller = new Poller($("live").dataset.url, {
  kind: "live",
  session: true,
  onData: (data) => {
    orders = data.orders;
    loaded = true;
    render();
  },
  onSuccess: ({ clockOffset: offset }) => {
    // Temps d'attente sur l'heure du serveur (en-tête Date), pas sur celle du téléphone
    if (offset !== null) {
      clockOffset = offset;
    }
    $("live-offline").hidden = true;
  },
  onError: (error) => {
    // Plus d'événement actif : rien à suivre, inutile de réessayer
    if (error.status === 404) {
      poller.stop();
      showFatal(error.message, { login: false });
      return;
    }
    $("live-offline").hidden = false;
  },
  // Session expirée : l'interrogation s'arrête, lien vers la connexion
  onFatal: (error) => showFatal(error.message, { login: true }),
});

function showFatal(message, { login }) {
  $("live-fatal-text").textContent = message;
  $("live-fatal-login").hidden = !login;
  $("live-fatal").hidden = false;
  $("live-offline").hidden = true;
}

function render() {
  if (!loaded) {
    return;
  }
  const now = Date.now() + clockOffset;
  const counts = countByStage(orders);
  $("live-summary").textContent = [
    `${counts.new} en cuisine`,
    `${counts.ready} prête${counts.ready > 1 ? "s" : ""}`,
    `${counts.served} partie${counts.served > 1 ? "s" : ""} ou remise${counts.served > 1 ? "s" : ""}`,
    `${counts.cancelled} annulée${counts.cancelled > 1 ? "s" : ""}`,
  ].join(" · ");

  const search = $("live-search").value;
  const visible = sortLive(orders.filter((o) => matchesSearch(o, search)));
  $("live-list").replaceChildren(...visible.map((o) => row(o, now)));
  $("live-none").hidden = visible.length > 0;
  $("live-none").textContent = search.trim()
    ? `Aucune commande ne correspond à « ${search.trim()} ».`
    : "Aucune commande pour l'instant.";
}

function row(order, now) {
  const late = isLate(order, now);
  return el("li", { class: ["live-row", statusClass(order.status), late ? "late" : ""].filter(Boolean).join(" ") }, [
    el("span", { class: "live-number", text: order.displayNumber }),
    el("span", { class: `pill ${statusClass(order.status)}`, text: statusLabel(order) }),
    order.tableNumber != null ? el("span", { class: "live-table", text: `Table ${order.tableNumber}` }) : null,
    el("span", { class: "live-time num", text: `Commandée à ${shortTime(order.createdAt)}` }),
    el("span", {
      class: "live-wait num",
      text: waitText(order, now) + (late ? " · En retard" : ""),
      attrs: { "aria-label": isOpen(order) ? `Attente : ${waitText(order, now)}${late ? ", en retard" : ""}` : `Terminée ${waitText(order, now)}` },
    }),
  ]);
}

$("live-search").addEventListener("input", render);
// Temps d'attente à jour même quand rien ne change
setInterval(render, 15000);
poller.start();
