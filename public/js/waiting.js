// Écran d'attente : tablette jumelée à un événement pas encore activé. Elle interroge le serveur
// toutes les 15 secondes et s'ouvre toute seule sur l'écran de son poste dès l'activation.
// Aucune commande possible ici ; celles déjà gardées dans la tablette partiront à l'ouverture.

import { getOutbox, getPairing, markRefused, saveDevice } from "./device-store.js";
import { entryUrl, openingMessage, opensLater, waitingKeptMessage } from "./entry-rules.js";
import { Poller } from "./poller.js";
import { keepScreenOn } from "./screen.js";
import { showWelcome } from "./welcome.js";

const $ = (id) => document.getElementById(id);
const urls = $("waiting").dataset;

const poller = new Poller("/api/me", {
  kind: "waiting",
  onData: receive,
  onSuccess: () => { $("waiting-offline").hidden = true; },
  onError: () => { $("waiting-offline").hidden = false; },
  onFatal: async (error) => {
    // Révoquée ou expirée : le jeton est gardé, la page de jumelage explique
    await markRefused(error.message).catch(() => {});
    window.location.replace(urls.pairUrl);
  },
});

async function receive(device) {
  await saveDevice(device).catch(() => {});
  if (device.event.active) {
    poller.stop();
    window.location.replace(entryUrl({ device }, urls));
    return;
  }
  render(device);
}

function render(device) {
  $("waiting-who").textContent = [device.name, device.event?.name].filter(Boolean).join(" · ");
  $("waiting-title").textContent = `${device.name} · prête`;
  $("waiting-text").textContent = openingMessage(device.event, new Date());
}

async function start() {
  const pairing = await getPairing().catch(() => null);
  // Non jumelée, refusée, ou déjà ouverte : l'écran qui convient
  const target = entryUrl(pairing, urls);
  if (target !== urls.waitingUrl) {
    window.location.replace(target);
    return;
  }
  render(pairing.device);
  const kept = waitingKeptMessage(await getOutbox().then((entries) => entries.length, () => 0));
  $("waiting-kept").textContent = kept ?? "";
  $("waiting-kept").hidden = !kept;
  // Jumelée plusieurs jours à l'avance : la batterie d'abord. Une tablette rallumée interroge aussitôt.
  if (!opensLater(pairing.device.event, new Date())) {
    keepScreenOn();
  }
  poller.start();
}

showWelcome();
start();
