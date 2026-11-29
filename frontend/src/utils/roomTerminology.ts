/** Formats the legacy room_number API value as a flexible rental-space identifier. */
export const formatSpaceIdentifier = (value?: string | null): string => {
  const identifier = value?.trim();
  if (!identifier) return '';
  if (/^(unit|bed\s*space|space|room)\b/i.test(identifier) || /\s/.test(identifier)) return identifier;
  return `Unit ${identifier}`;
};
