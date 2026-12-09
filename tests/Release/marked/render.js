// Renders the Markdown on standard input as Mattermost's web and desktop apps
// render a post: with Mattermost's fork of marked. marked.js and LICENSE are
// that fork's lib/marked.js and LICENSE at mattermost/marked
// 467bc9e99fc75d69424188dfbea7fe0409a9fc15, the commit Mattermost's web app
// pins, unchanged.
'use strict';

const marked = require('./marked.js');

let source = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => {
    source += chunk;
});
process.stdin.on('end', () => {
    process.stdout.write(marked(source));
});
