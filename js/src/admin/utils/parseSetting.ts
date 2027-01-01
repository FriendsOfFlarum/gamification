/**
 * Reads a setting that holds a JSON array, treating an empty or malformed one as an empty list.
 */
export default function parseSetting<T>(value: string | null | undefined): T[] {
  try {
    const parsed = JSON.parse(value || '[]');

    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}
