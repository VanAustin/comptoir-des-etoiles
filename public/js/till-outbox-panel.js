// Panneau « Commandes enregistrées sur la tablette » : en attente d'envoi, ou refusées et à vérifier.

import { el } from "./dom.js";
import { formatEuros } from "./money.js";

const $ = (id) => document.getElementById(id);

export function renderOutboxPanel(outbox) {
  $("outbox-list").replaceChildren(...outbox.entries.map((entry) => outboxRow(outbox, entry)));
  $("outbox-none").hidden = outbox.entries.length > 0;
  $("outbox-send").hidden = outbox.pending.length === 0;
}

function outboxRow(outbox, entry) {
  const blocked = entry.status === "blocked";
  const time = new Date(entry.createdAt).toLocaleTimeString("fr-FR", { hour: "2-digit", minute: "2-digit" });
  const payment = {
    card: "carte",
    offered: "offert · membre APE",
    mixed: `espèces ${formatEuros(entry.receivedCents ?? 0)} + carte ${formatEuros(entry.cardCents ?? 0)}`,
  }[entry.paymentMethod] ?? `espèces${entry.receivedCents !== null ? `, reçu ${formatEuros(entry.receivedCents)}` : ""}`;

  return el("li", { class: `track-row outbox-row${blocked ? " late" : " waiting"}` }, [
    el("span", { class: "track-number", text: entry.displayNumber }),
    el("span", { class: blocked ? "pill pill-revoked" : "pill pill-waiting", text: blocked ? "À vérifier" : "En attente" }),
    entry.tableNumber ? el("span", { class: "tag", text: `Table ${entry.tableNumber}` }) : null,
    el("span", { class: "track-time num", text: `encaissée à ${time}` }),
    el("span", { class: "outbox-detail" }, [
      el("span", { text: entry.lines.map((l) => `${l.quantity} × ${l.label}`).join(", ") }),
      el("span", { class: "num", text: ` · ${formatEuros(entry.totalCents)} · ${payment}` }),
    ]),
    blocked ? el("span", { class: "track-error", text: entry.error }) : null,
    blocked ? el("span", { class: "track-actions" }, [
      el("button", { class: "btn btn-small", text: "Réessayer", attrs: { type: "button" }, on: { click: () => outbox.retry(entry.uuid) } }),
      confirmButton("Ressaisie faite : retirer", () => outbox.discard(entry.uuid)),
    ]) : null,
  ]);
}

/** Bouton à toucher deux fois : la confirmation se fait dans la page, sans fenêtre système. */
function confirmButton(label, action) {
  const button = el("button", { class: "btn btn-small btn-danger", text: label, attrs: { type: "button" } });
  let timer = null;
  button.addEventListener("click", () => {
    if (!timer) {
      button.textContent = "Toucher encore pour confirmer";
      timer = setTimeout(() => { timer = null; button.textContent = label; }, 4000);
      return;
    }
    clearTimeout(timer);
    action();
  });
  return button;
}
