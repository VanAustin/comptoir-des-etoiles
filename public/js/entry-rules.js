// Point d'entrée de la tablette : décisions en fonctions pures (tests/js/entry-rules.test.js).

/** Écran de chaque rôle, à partir des adresses de la page (data-till-url…). */
export function screenFor(role, urls) {
  return { caisse: urls.tillUrl, cuisine: urls.kitchenUrl, affichage: urls.arrivalsUrl }[role] ?? null;
}

/**
 * Où va une tablette qui s'ouvre ? L'écran de son rôle ; l'écran d'attente si son événement n'est
 * pas activé ; la page de jumelage si elle n'est pas jumelée, ou si le serveur a refusé son
 * jumelage la dernière fois.
 * @param {{refused?: string, device?: {role?: string, event?: {active?: boolean}}}|null} pairing
 */
export function entryUrl(pairing, urls) {
  const screen = pairing && !pairing.refused ? screenFor(pairing.device?.role, urls) : null;
  if (!screen) {
    return urls.pairUrl;
  }
  return isWaiting(pairing.device) ? urls.waitingUrl : screen;
}

/** Événement pas activé, d'après la dernière réponse du serveur. Jumelage d'avant ce réglage : ouvert. */
export function isWaiting(device) {
  return device?.event?.active === false;
}

/** Refus du serveur parce que l'événement n'est pas actif (ApiAccessDeniedHandler) : attendre, ne rien perdre. */
export function isEventClosed(error) {
  return error?.status === 403 && error.data?.code === "event_not_active";
}

/** « L'événement ouvre le samedi 27 février. » @param {{name: string, date: string}} event date : AAAA-MM-JJ */
export function openingMessage(event, now) {
  const [year, month, day] = String(event?.date ?? "").split("-").map(Number);
  const date = new Date(year, month - 1, day);
  if (Number.isNaN(date.getTime())) {
    return "L'événement n'est pas encore ouvert.";
  }
  const days = Math.round((date - new Date(now.getFullYear(), now.getMonth(), now.getDate())) / 86400000);
  if (days < 0) {
    return `« ${event.name} » n'est plus l'événement ouvert.`;
  }
  if (days === 0) {
    return "L'événement ouvre aujourd'hui.";
  }
  return `L'événement ouvre le ${date.toLocaleDateString("fr-FR", { weekday: "long", day: "numeric", month: "long" }).replace(" 1 ", " 1er ")}.`;
}

/** L'événement ouvre-t-il un autre jour ? Alors l'écran d'attente ne garde pas la tablette allumée. */
export function opensLater(event, now) {
  const today = [now.getFullYear(), now.getMonth() + 1, now.getDate()].map((n) => String(n).padStart(2, "0")).join("-");
  return String(event?.date ?? "") > today;
}

/** Commandes encaissées pas encore envoyées, sur l'écran d'attente ; null s'il n'y en a pas. */
export function waitingKeptMessage(count) {
  if (!(count > 0)) {
    return null;
  }
  return count > 1
    ? `${count} commandes encaissées sont gardées dans cette tablette. Elles partiront si l'événement est rouvert : prévenez le ou la responsable.`
    : "1 commande encaissée est gardée dans cette tablette. Elle partira si l'événement est rouvert : prévenez le ou la responsable.";
}

/** Message bref sur l'écran du rôle, juste après le jumelage. */
export function welcomeMessage(device, previousName = null) {
  const message = `Tablette jumelée : ${device.name}`;
  return previousName ? `${message}. Pensez à révoquer « ${previousName} » dans l'administration.` : message;
}

/** Commandes encore dans la tablette alors qu'elle n'est plus jumelée ; null s'il n'y en a pas. */
export function keptOrdersMessage(count) {
  if (!Number.isFinite(count) || count < 1) {
    return null;
  }
  const kept = count > 1 ? `${count} commandes encaissées restent gardées` : "1 commande encaissée reste gardée";
  return `${kept} dans cette tablette. Rien n'est effacé : prévenez le ou la responsable avant de la jumeler à nouveau. Une fois jumelée comme caisse, elle les affichera « À vérifier ».`;
}

/**
 * iPhone et iPad : Safari et l'application installée ne partagent pas leur jumelage, et un code ne
 * sert qu'une fois. Le lien du QR code s'ouvre toujours dans Safari : il faut demander avant de
 * consommer le code. standalone : navigator.standalone, absent sur les autres appareils.
 */
export function mustAskBeforePairing(standalone) {
  return standalone === false;
}
