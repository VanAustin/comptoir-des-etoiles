// Page /appairer : échange du code contre le jeton, puis ouverture de l'écran du rôle.
// Tablette déjà jumelée (icône des réglages) : ses informations, et l'annulation du jumelage.
//
// Le code se saisit à la main, ou arrive par un lien /appairer#code=K7QM-3XRP (commande
// app:dev:test-devices, QR code). Les décisions sont dans pair-link.js et entry-rules.js.

import { apiFetch, ApiError } from "./api.js";
import { REQUEST_TIMEOUT_MS } from "./poll-rules.js";
import { clearPairing, getOutbox, getPairing, markRefused, replacePairing, savePairing } from "./device-store.js";
import { entryUrl, isWaiting, keptOrdersMessage, mustAskBeforePairing, screenFor, welcomeMessage } from "./entry-rules.js";
import {
  decideLinkPairing,
  formatCode,
  keepCodeAfterFailure,
  normalizeCode,
  readLinkCode,
  replaceQuestion,
  unpairWarning,
  waitingMessage,
} from "./pair-link.js";
import { leaveWelcome } from "./welcome.js";

const ROLE_LABELS = { caisse: "Caisse", cuisine: "Passe", affichage: "Écran Arrivées" };
const CONFIRM_DELAY_MS = 4000;
const STORAGE_ERROR = "Ce navigateur ne permet pas d'enregistrer le jumelage. Utilisez Chrome, hors navigation privée.";
const BROKEN_LINK = "Ce lien de jumelage est incomplet. Saisissez le code affiché dans l'administration.";

const loading = document.getElementById("pair-loading");
const notice = document.getElementById("pair-notice");
const formSection = document.getElementById("pair-form-section");
const replaceSection = document.getElementById("replace-section");
const pairedSection = document.getElementById("paired-section");
const iosSection = document.getElementById("ios-section");
const title = document.getElementById("pair-title");
const reason = document.getElementById("pair-reason");
const keptOrders = document.getElementById("pair-kept");
const retryButton = document.getElementById("pair-retry");
const form = document.getElementById("pair-form");
const codeInput = document.getElementById("code");
const errorBox = document.getElementById("pair-error");
const offlineNote = document.getElementById("paired-offline");
const unpairButton = document.getElementById("unpair");
const replaceConfirm = document.getElementById("replace-confirm");
const replaceCancel = document.getElementById("replace-cancel");
const continueLink = document.getElementById("continue");

/** Code du lien en attente de confirmation (tablette déjà jumelée). */
let pendingLinkCode = null;

function showNotice(message, kind = "info") {
  notice.textContent = message;
  notice.className = `alert alert-${kind}`;
  notice.hidden = !message;
}

function showError(message) {
  errorBox.textContent = message;
  errorBox.hidden = !message;
}

function showSection(section) {
  loading.hidden = true;
  for (const element of [formSection, replaceSection, pairedSection, iosSection]) {
    element.hidden = element !== section;
  }
}

/**
 * Tablette non jumelée, ou plus jumelée (refused : raison donnée par le serveur).
 * Les commandes encore gardées dans la tablette sont annoncées, jamais effacées.
 */
async function showForm(message = "", code = "", refused = null) {
  const kept = keptOrdersMessage(await waitingCount());
  title.textContent = refused ? "Cette tablette n'est plus jumelée" : "Cette tablette n'est pas encore jumelée";
  reason.textContent = refused ?? "";
  reason.hidden = !refused;
  retryButton.hidden = !refused;
  keptOrders.textContent = kept ?? "";
  keptOrders.hidden = !kept;
  showSection(formSection);
  codeInput.value = code ? formatCode(code) : "";
  showError(message);
  codeInput.focus();
}

function showPaired(device, offline = false) {
  const values = {
    name: device.name,
    role: ROLE_LABELS[device.role] ?? device.role,
    tillLetter: device.tillLetter ?? "—",
    event: device.event?.name ?? "",
  };
  for (const element of pairedSection.querySelectorAll("[data-info]")) {
    element.textContent = values[element.dataset.info];
  }
  offlineNote.hidden = !offline;
  // Une confirmation d'annulation du jumelage laissée ouverte ne réapparaît pas
  document.getElementById("unpair-confirm").hidden = true;
  unpairButton.hidden = false;
  if (screenFor(device.role, continueLink.dataset)) {
    continueLink.href = entryUrl({ device }, continueLink.dataset);
  }
  title.textContent = "Tablette jumelée";
  showSection(pairedSection);
}

/** Jumelage réussi : enregistré, puis ouverture directe de l'écran du rôle. */
async function finishPairing(result, previousName = null) {
  await replacePairing({ token: result.token, expiresAt: result.expiresAt, device: result.device });
  const screen = screenFor(result.device.role, continueLink.dataset);
  if (!screen) {
    showPaired(result.device);
    return;
  }
  await leaveWelcome(welcomeMessage(result.device, previousName));
  window.location.replace(isWaiting(result.device) ? continueLink.dataset.waitingUrl : screen);
}

/**
 * Bouton à confirmer en deux appuis, dans la page (pas de fenêtre système) : le premier
 * appui l'arme pour quelques secondes, le second lance l'action.
 */
function twoStep(button, action) {
  const label = button.textContent;
  let timer = null;
  const disarm = () => {
    clearTimeout(timer);
    delete button.dataset.armed;
    button.textContent = label;
  };
  button.addEventListener("click", () => {
    if (button.dataset.armed !== "1") {
      button.dataset.armed = "1";
      button.textContent = "Toucher encore pour confirmer";
      timer = setTimeout(disarm, CONFIRM_DELAY_MS);
      return;
    }
    disarm();
    action();
  });
  return disarm;
}

async function waitingCount() {
  // Stockage illisible : on ne sait pas, donc on refuse par prudence
  return getOutbox().then((entries) => entries.length, () => Number.POSITIVE_INFINITY);
}

/** Échange le code contre un jeton. Rejette avec une ApiError (statut 0 sans réponse du serveur). */
function exchange(code) {
  return apiFetch("/api/pair", { method: "POST", body: { code: formatCode(code) }, auth: false });
}

function errorStatus(error) {
  return error instanceof ApiError ? error.status : null;
}

function errorText(error) {
  return error instanceof ApiError ? error.message : "Le jumelage n'a pas pu être enregistré sur la tablette. Réessayez.";
}

// Saisie : majuscules, tiret ajouté après le 4e caractère
codeInput.addEventListener("input", () => {
  const raw = codeInput.value.toUpperCase().replace(/[^A-Z0-9]/g, "").slice(0, 8);
  codeInput.value = raw.length > 4 ? `${raw.slice(0, 4)}-${raw.slice(4)}` : raw;
});

form.addEventListener("submit", async (event) => {
  event.preventDefault();
  const code = normalizeCode(codeInput.value);
  if (!code) {
    showError("Le code comporte 8 caractères, par exemple K7QM-3XRP.");
    return;
  }

  const button = form.querySelector("button[type=submit]");
  button.disabled = true;
  showError("");
  showNotice("");
  try {
    await finishPairing(await exchange(code));
  } catch (error) {
    showError(errorText(error));
  } finally {
    button.disabled = false;
  }
});

// Annulation du jumelage : confirmée dans la page, avec ce que la tablette ne pourra plus faire
const unpairConfirm = document.getElementById("unpair-confirm");
const unpairError = document.getElementById("unpair-error");

function closeUnpairConfirm() {
  unpairConfirm.hidden = true;
  unpairButton.hidden = false;
}

unpairButton.addEventListener("click", async () => {
  // Des commandes encaissées sans réseau attendent encore : sans le jumelage, elles ne pourraient plus partir
  const count = await waitingCount();
  if (count > 0) {
    unpairError.hidden = false;
    unpairError.textContent = Number.isFinite(count) ? waitingMessage(count, "d'annuler le jumelage") : STORAGE_ERROR;
    return;
  }
  unpairError.hidden = true;
  const pairing = await getPairing().catch(() => null);
  document.getElementById("unpair-warning").textContent = unpairWarning(pairing?.device?.role);
  unpairButton.hidden = true;
  unpairConfirm.hidden = false;
  document.getElementById("unpair-cancel").focus();
});

document.getElementById("unpair-cancel").addEventListener("click", () => {
  closeUnpairConfirm();
  unpairButton.focus();
});

document.getElementById("unpair-yes").addEventListener("click", async () => {
  // Vérifié à nouveau : une commande hors ligne a pu être gardée entre-temps
  const count = await waitingCount();
  if (count > 0) {
    closeUnpairConfirm();
    unpairError.hidden = false;
    unpairError.textContent = Number.isFinite(count) ? waitingMessage(count, "d'annuler le jumelage") : STORAGE_ERROR;
    return;
  }
  closeUnpairConfirm();
  await clearPairing();
  showNotice("");
  showForm();
});

// Remplacement du jumelage par celui du lien, en deux temps
const disarmReplace = twoStep(replaceConfirm, async () => {
  const code = pendingLinkCode;
  pendingLinkCode = null;
  const previous = await getPairing().catch(() => null);
  const count = await waitingCount();
  if (count > 0) {
    showNotice(Number.isFinite(count) ? waitingMessage(count, "de remplacer le jumelage") : STORAGE_ERROR, "error");
    await verifyPairing(previous);
    return;
  }
  replaceConfirm.disabled = true;
  try {
    await finishPairing(await exchange(code), previous?.device?.name);
  } catch (error) {
    // L'ancien jumelage n'a pas été touché
    showNotice(`Jumelage non remplacé : ${errorText(error)}`, "error");
    await verifyPairing(previous);
  } finally {
    replaceConfirm.disabled = false;
  }
});

replaceCancel.addEventListener("click", async () => {
  pendingLinkCode = null;
  disarmReplace();
  showNotice("");
  await verifyPairing(await getPairing().catch(() => null));
});

/** Tablette pas encore jumelée, lien reçu : jumelage tout de suite. */
async function pairFromLink(code) {
  showSection(null);
  loading.hidden = false;
  loading.textContent = "Jumelage en cours…";
  try {
    await finishPairing(await exchange(code));
  } catch (error) {
    // Code expiré ou déjà utilisé : champ vide, pour une saisie à la main.
    // Serveur injoignable : le code reste dans le champ, il n'est plus dans l'adresse.
    showForm(errorText(error), keepCodeAfterFailure(errorStatus(error)) ? code : "");
  }
}

/**
 * Le serveur reconnaît-il encore la tablette ? Refusée (révoquée, expirée, autre événement activé) :
 * marquée comme telle, mais le jeton est gardé jusqu'à un nouveau jumelage (voir markRefused).
 * @returns {Promise<{pairing: object, offline: boolean}>} refused présent si la tablette n'est plus jumelée
 */
async function checkPairing(pairing) {
  try {
    const checked = { ...pairing, device: await apiFetch("/api/me", { timeout: REQUEST_TIMEOUT_MS }) };
    delete checked.refused;
    await savePairing(checked);
    return { pairing: checked, offline: false };
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      await markRefused(error.message);
      return { pairing: { ...pairing, refused: error.message }, offline: false };
    }
    // Serveur injoignable ou indisponible : le jumelage est conservé tel quel
    return { pairing, offline: true };
  }
}

function showChecked({ pairing, offline }) {
  if (pairing.refused) {
    return showForm("", "", pairing.refused);
  }
  return showPaired(pairing.device, offline);
}

/** Déjà jumelée : ses informations, ou la raison pour laquelle elle ne l'est plus. */
async function verifyPairing(pairing) {
  await (pairing ? showChecked(await checkPairing(pairing)) : showForm());
}

// Bon événement réactivé après une erreur : la tablette refonctionne sans nouveau code
retryButton.addEventListener("click", async () => {
  retryButton.disabled = true;
  const { pairing } = await checkPairing(await getPairing());
  retryButton.disabled = false;
  if (pairing.refused) {
    showForm("", "", pairing.refused);
    return;
  }
  const screen = screenFor(pairing.device.role, continueLink.dataset) ? entryUrl(pairing, continueLink.dataset) : continueLink.href;
  window.location.replace(screen);
});

/** iPhone, dans Safari : le code n'est pas encore utilisé, à taper dans l'application si elle est installée. */
function askWhereToPair(code) {
  title.textContent = "Où utiliser ce code ?";
  document.getElementById("ios-code").textContent = formatCode(code);
  document.getElementById("ios-here").onclick = () => pairFromLink(code);
  showSection(iosSection);
}

async function start() {
  // Le code du lien est retiré de l'adresse tout de suite : ni affiché, ni gardé dans l'historique
  const link = readLinkCode(window.location.hash);
  if (link.present) {
    history.replaceState(null, "", window.location.pathname + window.location.search);
  }

  if (!("indexedDB" in window)) {
    showForm(STORAGE_ERROR);
    return;
  }
  let pairing;
  try {
    pairing = await getPairing();
  } catch {
    showForm(STORAGE_ERROR);
    return;
  }

  if (!link.present) {
    await verifyPairing(pairing);
    return;
  }
  if (!link.code) {
    showNotice(BROKEN_LINK, "error");
    await verifyPairing(pairing);
    return;
  }

  // Plus reconnue par le serveur : un nouveau code la jumelle directement, sans rien à confirmer
  if (pairing) {
    ({ pairing } = await checkPairing(pairing));
  }
  const decision = decideLinkPairing({ pairing, waitingCount: pairing ? await waitingCount() : 0 });
  if (decision.action === "pair") {
    if (mustAskBeforePairing(navigator.standalone)) {
      askWhereToPair(link.code);
    } else {
      await pairFromLink(link.code);
    }
  } else if (decision.action === "blocked") {
    showNotice(Number.isFinite(decision.count) ? waitingMessage(decision.count, "de remplacer le jumelage") : STORAGE_ERROR, "error");
    await verifyPairing(pairing);
  } else {
    pendingLinkCode = link.code;
    document.getElementById("replace-question").textContent = replaceQuestion(decision.deviceName);
    showSection(replaceSection);
  }
}

// QR code scanné alors que cette page est déjà ouverte : seule la fin de l'adresse change, sans rechargement
window.addEventListener("hashchange", () => window.location.reload());

start();
