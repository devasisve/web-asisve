import type { InstagramPost } from "../types/instagram";

const BEHOLD_URL = "https://feeds.behold.so/NZV3TXLHs6tdYAWabgJ7";
const FALLBACK_PROFILE_URL = "https://www.instagram.com/asisve_madrid/";

const ALLOWED_LINK_HOSTS = new Set(["instagram.com", "www.instagram.com"]);
const ALLOWED_IMAGE_HOSTS = new Set(["behold.pictures", "cdn2.behold.pictures"]);

function sanitizeInstagramUrl(rawUrl: unknown): string {
  if (typeof rawUrl !== "string") return FALLBACK_PROFILE_URL;
  try {
    const parsed = new URL(rawUrl);
    if (parsed.protocol === "https:" && ALLOWED_LINK_HOSTS.has(parsed.hostname)) {
      return parsed.toString();
    }
  } catch {
    // Invalid URL
  }
  return FALLBACK_PROFILE_URL;
}

function sanitizeImageUrl(rawUrl: unknown): string | undefined {
  if (typeof rawUrl !== "string") return undefined;
  try {
    const parsed = new URL(rawUrl);
    const host = parsed.hostname;
    const isAllowedHost =
      ALLOWED_IMAGE_HOSTS.has(host) ||
      host.endsWith(".cdninstagram.com") ||
      host.endsWith(".fbcdn.net");

    if (parsed.protocol === "https:" && isAllowedHost) {
      return parsed.toString();
    }
  } catch {
    // Invalid URL
  }
  return undefined;
}

export class InstagramService {
  static async getFeed(
    limit: number = 3,
    reelsOnly: boolean = false
  ): Promise<{ posts: InstagramPost[]; isDemo: boolean }> {
    if (!BEHOLD_URL) {
      return { posts: [], isDemo: true };
    }

    try {
      const response = await fetch(BEHOLD_URL, {
        headers: { Accept: "application/json" },
      });

      if (!response.ok) {
        console.warn("Instagram feed response not OK:", response.status);
        return { posts: [], isDemo: true };
      }

      const data = await response.json();

      if (data && Array.isArray(data.posts)) {
        let postsData = data.posts;

        if (reelsOnly) {
          postsData = postsData.filter(
            (p: any) => p.mediaType === "VIDEO" || p.isReel
          );
        }

        const posts: InstagramPost[] = postsData
          .slice(0, limit)
          .map((post: any) => {
            // Prefer Behold CDN URLs from 'sizes' object
            const beholdMedia =
              sanitizeImageUrl(post.sizes?.large?.mediaUrl) ||
              sanitizeImageUrl(post.sizes?.full?.mediaUrl);
            const beholdThumb =
              sanitizeImageUrl(post.sizes?.medium?.mediaUrl) ||
              sanitizeImageUrl(post.sizes?.small?.mediaUrl);

            const fallbackThumb =
              sanitizeImageUrl(post.thumbnailUrl) ||
              sanitizeImageUrl(post.thumbnail_url) ||
              sanitizeImageUrl(post.thumbnail);
            const fallbackMedia =
              sanitizeImageUrl(post.mediaUrl) ||
              sanitizeImageUrl(post.media_url);

            const caption =
              typeof post.caption === "string"
                ? post.caption
                : typeof post.text === "string"
                  ? post.text
                  : "";

            const rawMediaType = post.mediaType || post.media_type || "IMAGE";
            const mediaType: InstagramPost["mediaType"] =
              rawMediaType === "VIDEO" || rawMediaType === "CAROUSEL_ALBUM"
                ? rawMediaType
                : "IMAGE";

            return {
              id: String(post.id ?? ""),
              mediaUrl: beholdMedia || beholdThumb || fallbackMedia || "",
              thumbnailUrl: beholdThumb || beholdMedia || fallbackThumb,
              permalink: sanitizeInstagramUrl(post.permalink),
              caption,
              mediaType,
              isReel: mediaType === "VIDEO" || Boolean(post.isReel),
              timestamp: typeof post.timestamp === "string" ? post.timestamp : undefined,
              sizes: post.sizes,
            };
          })
          .filter((post: InstagramPost) => Boolean(post.thumbnailUrl || post.mediaUrl));

        return { posts, isDemo: false };
      }

      return { posts: [], isDemo: true };
    } catch (error) {
      console.error("Error fetching Instagram feed:", error);
      return { posts: [], isDemo: true };
    }
  }
}
