// Which site an address belongs to: two addresses are the same site when their registrable domains match
// (mail.google.com and accounts.google.com are both google.com; bbc.co.uk is a site, not co.uk). A bar decides from
// this whether a page's new window becomes a tab here or a window of its own. Plain functions, tested in Node.

/** Suffixes under which the next label is the site (country second levels and hosts that give everyone a subdomain). */
export const TWO_LEVEL = new Set([
  'co.uk', 'org.uk', 'ac.uk', 'gov.uk', 'me.uk', 'net.uk', 'ltd.uk', 'plc.uk', 'sch.uk', 'nhs.uk',
  'co.jp', 'ne.jp', 'or.jp', 'ac.jp', 'go.jp', 'com.au', 'net.au', 'org.au', 'edu.au', 'gov.au', 'id.au',
  'co.nz', 'org.nz', 'net.nz', 'govt.nz', 'ac.nz', 'com.br', 'net.br', 'org.br', 'gov.br', 'co.za', 'org.za',
  'co.in', 'net.in', 'org.in', 'firm.in', 'gen.in', 'ind.in', 'co.kr', 'or.kr', 'ne.kr', 'com.mx', 'org.mx',
  'com.ar', 'com.tr', 'com.sg', 'com.hk', 'com.tw', 'com.cn', 'net.cn', 'org.cn', 'gov.cn', 'com.my', 'co.id',
  'com.ph', 'com.vn', 'com.ua', 'com.pl', 'com.pe', 'com.co', 'com.ec', 'com.eg', 'com.ng', 'co.il', 'org.il',
  'ac.il', 'co.th', 'com.pk', 'com.bd', 'com.sa', 'co.ke', 'com.ve', 'com.uy', 'com.py', 'com.bo', 'com.gt',
  'github.io', 'gitlab.io', 'pages.dev', 'vercel.app', 'netlify.app', 'herokuapp.com', 'web.app', 'firebaseapp.com',
  'appspot.com', 'blogspot.com', 'wordpress.com', 'tumblr.com', 'azurewebsites.net', 'cloudfront.net',
  'amazonaws.com', 'myshopify.com', 'wixsite.com', 'squarespace.com', 'readthedocs.io', 'notion.site',
  'substack.com', 'neocities.org', 'glitch.me', 'repl.co', 'fly.dev', 'onrender.com', 'surge.sh', 'hubspotpagebuilder.com',
]);

/** The host of an address, lower case, without a trailing dot; '' when it isn't an address. */
export function host(url) {
  try {
    return new URL(url).hostname.toLowerCase().replace(/\.$/, '');
  } catch {
    return '';
  }
}

/** http(s) only. */
export function isWeb(url) {
  try {
    const u = new URL(url);
    return u.protocol === 'http:' || u.protocol === 'https:';
  } catch {
    return false;
  }
}

/** The registrable domain of a host: www.bbc.co.uk → bbc.co.uk, mail.google.com → google.com, an IP as it is. */
export function registrable(h) {
  h = String(h || '').toLowerCase().replace(/\.$/, '');
  if (!h || /^[\d.]+$/.test(h) || h.includes(':') || h.startsWith('[')) return h;
  const parts = h.split('.');
  if (parts.length <= 2) return h;
  const last2 = parts.slice(-2).join('.');
  if (TWO_LEVEL.has(last2)) return parts.slice(-3).join('.');
  return last2;
}

/** Are two addresses on the same site? Empty or non-web addresses never are. */
export function sameSite(a, b) {
  const ha = host(a);
  const hb = host(b);
  if (!ha || !hb) return false;
  return registrable(ha) === registrable(hb);
}
