/** Second-level labels that belong to the suffix, as in example.co.uk. */
const SECOND_LEVEL_SUFFIXES = ['ac', 'co', 'com', 'edu', 'gov', 'net', 'org'];

/**
 * Primary domain of a host name: sub.example.com → example.com.
 * Keep in step with VerificationEmails::primaryDomain() in the backend.
 */
function primaryDomain(domain: string): string {
  const parts = domain.trim().toLowerCase().split('.');
  const hasSecondLevelSuffix =
    parts.length > 2 &&
    parts[parts.length - 1].length === 2 &&
    SECOND_LEVEL_SUFFIXES.includes(parts[parts.length - 2]);
  return parts.slice(hasSecondLevelSuffix ? -3 : -2).join('.');
}

export function defaultVerificationEmail(domain: string): string {
  return `webmaster@${primaryDomain(domain)}`;
}

/** Whether the address is on the domain itself or on one of its parents. */
export function emailCoversDomain(email: string, domain: string): boolean {
  const host = email.split('@')[1]?.trim().toLowerCase();
  return Boolean(host) && `.${domain.toLowerCase()}`.endsWith(`.${host}`);
}
