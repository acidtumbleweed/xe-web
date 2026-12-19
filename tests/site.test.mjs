// Same-site rules the bar decides tabs and windows by. Run: node tests/site.test.mjs
import { host, isWeb, registrable, sameSite } from '../public/js/site.js';

let passed = 0;
let failed = 0;
function eq(got, want, what) {
  if (JSON.stringify(got) === JSON.stringify(want)) { passed++; return; }
  failed++;
  console.log(`FAIL ${what}\n  got:  ${JSON.stringify(got)}\n  want: ${JSON.stringify(want)}`);
}

eq(host('https://Mail.Google.com/x'), 'mail.google.com', 'a host, lower case');
eq(host('nope'), '', 'not an address');
eq(isWeb('https://a.b'), true, 'https is web');
eq(isWeb('ftp://a.b'), false, 'ftp is not');
eq(isWeb('about:blank'), false, 'about:blank is not');
eq(registrable('mail.google.com'), 'google.com', 'the registrable domain');
eq(registrable('www.bbc.co.uk'), 'bbc.co.uk', 'a two-level suffix');
eq(registrable('acidtumbleweed.github.io'), 'acidtumbleweed.github.io', 'a hosting suffix: each account its own site');
eq(registrable('example.org'), 'example.org', 'already registrable');
eq(registrable('localhost'), 'localhost', 'a bare name');
eq(registrable('127.0.0.1'), '127.0.0.1', 'an IP');
eq(registrable('a.b.c.example.com'), 'example.com', 'deep subdomains');
eq(sameSite('https://mail.google.com/mail', 'https://accounts.google.com/signin'), true, 'two Google hosts are one site');
eq(sameSite('https://github.com/x', 'https://gist.github.com/y'), true, 'GitHub and its gists');
eq(sameSite('https://github.com/x', 'https://docs.github.com/y'), true, 'and its docs');
eq(sameSite('https://github.com/x', 'https://example.org/'), false, 'another site');
eq(sameSite('https://a.github.io/', 'https://b.github.io/'), false, 'two github.io accounts are different sites');
eq(sameSite('https://x.example', ''), false, 'an empty address is never the same site');
eq(sameSite('https://x.example', 'about:blank'), false, 'nor about:blank (the bar treats it as its own)');
eq(sameSite('http://x.example/a', 'https://x.example/b'), true, 'the scheme does not matter');

console.log(`${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
