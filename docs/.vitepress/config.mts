import { existsSync, statSync } from 'node:fs'
import { dirname, posix, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { slug } from 'github-slugger'
import { defineConfig } from 'vitepress'
import { withMermaid } from 'vitepress-plugin-mermaid'

const repository = 'https://github.com/symfony-swoole/swoole-bundle'
const branch = 'develop'
const demo = 'https://github.com/symfony-swoole/swoole-bundle-symfony-demo'
const repositoryRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..')

/**
 * The pages are also read on GitHub, where a link such as ../src/Server/HttpServer.php opens the file. On the site
 * there is nothing at that address, so links that leave docs/ go to the file or directory on GitHub instead.
 */
function linkOutsideDocsToGitHub(href: string, page: string): string | null {
    if (/^[a-z][a-z0-9+.-]*:/i.test(href) || href.startsWith('#') || href.startsWith('/')) {
        return null
    }

    const [path, hash] = href.split('#', 2)
    const target = posix.normalize(posix.join('docs', posix.dirname(page), path))

    if (target.startsWith('docs/')) {
        return null
    }

    const absolute = resolve(repositoryRoot, target)
    const kind = existsSync(absolute) && statSync(absolute).isDirectory() ? 'tree' : 'blob'

    return `${repository}/${kind}/${branch}/${target}${hash === undefined ? '' : `#${hash}`}`
}

// withMermaid renders the ```mermaid blocks, which GitHub renders too.
export default withMermaid(defineConfig({
    title: 'Swoole Bundle',
    description: 'Run Symfony on Swoole or OpenSwoole: a long-running HTTP server, coroutines, Messenger on task workers.',
    base: '/swoole-bundle/',
    cleanUrls: true,
    srcExclude: ['**/node_modules/**'],
    // Pages tell you to open the server you just started, on localhost.
    ignoreDeadLinks: 'localhostLinks',

    markdown: {
        // The same anchors GitHub gives headings, so links to a section work on both.
        anchor: { slugify: slug },
        config(md) {
            md.core.ruler.push('links_outside_docs', (state) => {
                const page: string = state.env.relativePath ?? ''

                for (const block of state.tokens) {
                    for (const token of block.children ?? []) {
                        if (token.type !== 'link_open') {
                            continue
                        }

                        const href = token.attrGet('href')
                        const rewritten = href === null ? null : linkOutsideDocsToGitHub(href, page)

                        if (rewritten !== null) {
                            token.attrSet('href', rewritten)
                        }
                    }
                }
            })
        },
    },

    mermaid: {},

    themeConfig: {
        nav: [
            { text: 'Guide', link: '/getting-started' },
            {
                text: 'Reference',
                items: [
                    { text: 'Configuration', link: '/configuration-reference' },
                    { text: 'Console commands', link: '/console-commands' },
                ],
            },
            { text: 'Contributing', link: '/architecture' },
            { text: 'Demo', link: '/demo' },
            {
                text: 'v0.37',
                items: [
                    { text: 'Releases', link: `${repository}/releases` },
                    { text: 'Changelog', link: `${repository}/blob/${branch}/CHANGELOG.md` },
                ],
            },
        ],

        sidebar: [
            {
                text: 'Introduction',
                items: [
                    { text: 'Getting started', link: '/getting-started' },
                    { text: 'The demo application', link: '/demo' },
                ],
            },
            {
                text: 'Guides',
                items: [
                    { text: 'Run the server in Docker', link: '/docker-usage' },
                    { text: 'Tune OPcache, the JIT and io_uring', link: '/performance-settings' },
                    { text: 'Hot module reload', link: '/hot-module-reload' },
                    { text: 'Liveness endpoint', link: '/swoole-health' },
                    { text: 'WebSocket server', link: '/websocket' },
                    { text: 'Sessions in shared memory', link: '/swoole-session' },
                    { text: 'Doctrine', link: '/swoole-doctrine' },
                ],
            },
            {
                text: 'Task workers',
                items: [
                    { text: 'Messenger on task workers', link: '/swoole-task-symfony-messenger-transport' },
                    { text: 'Commands in task workers', link: '/swoole-task-worker-commands' },
                ],
            },
            {
                text: 'Coroutines (alpha)',
                items: [
                    { text: 'How coroutines work', link: '/coroutines' },
                    { text: 'Turn on coroutines', link: '/coroutines-setup' },
                ],
            },
            {
                text: 'Logging and debugging',
                items: [
                    { text: 'Access logs', link: '/swoole-access-logs' },
                    { text: 'Context on log records', link: '/swoole-logging-context' },
                    { text: 'Step debugging with Xdebug', link: '/swoole-xdebug' },
                    { text: 'Profiling and monitoring', link: '/swoole-blackfire' },
                ],
            },
            {
                text: 'Reference',
                items: [
                    { text: 'Configuration', link: '/configuration-reference' },
                    { text: 'Console commands', link: '/console-commands' },
                ],
            },
            {
                text: 'Contributing',
                items: [
                    { text: 'Architecture', link: '/architecture' },
                    { text: 'Contributing guide', link: `${repository}/blob/${branch}/CONTRIBUTING.md` },
                    { text: 'Security policy', link: `${repository}/blob/${branch}/SECURITY.md` },
                ],
            },
        ],

        socialLinks: [{ icon: 'github', link: repository }],

        editLink: {
            pattern: `${repository}/edit/${branch}/docs/:path`,
            text: 'Edit this page on GitHub',
        },

        search: { provider: 'local' },

        outline: { level: [2, 3] },

        footer: {
            message: 'Released under the MIT License. Sponsored by <a href="https://blackfire.io/">Blackfire.io</a>.',
        },
    },
}))
