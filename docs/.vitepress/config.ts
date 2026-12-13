import { defineConfig } from 'vitepress'

export default defineConfig({
  title: 'php-sync-tool',
  description: 'Synchronize MySQL/MariaDB databases and files between systems over SSH/rsync/SFTP with framework credential auto-detection',

  base: '/php-sync-tool/',

  srcExclude: ['development/**'],

  rewrites: {
    'README.md': 'index.md',
  },

  markdown: {
    // `rewrites` does not apply to links, so README.md links would point at a page that is never built.
    config(md) {
      const linkOpen = md.renderer.rules.link_open!
      md.renderer.rules.link_open = (tokens, idx, options, env, self) => {
        const href = tokens[idx].attrGet('href')
        if (href && !/^[a-z]+:/i.test(href) && /(^|\/)README\.md(#|$)/.test(href)) {
          tokens[idx].attrSet('href', href.replace(/README\.md/, 'index.md'))
        }
        return linkOpen(tokens, idx, options, env, self)
      }
    },
  },

  head: [
    ['link', { rel: 'icon', type: 'image/png', href: '/php-sync-tool/logo.png' }],
    ['meta', { name: 'theme-color', content: '#777bb3' }],
    ['meta', { property: 'og:type', content: 'website' }],
    ['meta', { property: 'og:title', content: 'php-sync-tool' }],
    ['meta', { property: 'og:description', content: 'PHP database & file synchronization tool with framework credential auto-detection' }],
  ],

  themeConfig: {
    logo: '/logo.png',

    nav: [
      { text: 'Usage', link: '/usage' },
      { text: 'Configuration', link: '/configuration' },
      { text: 'Reference', link: '/reference' },
      {
        text: 'Links',
        items: [
          { text: 'Packagist', link: 'https://packagist.org/packages/konradmichalik/php-sync-tool' },
          { text: 'db-sync-tool (predecessor)', link: 'https://github.com/konradmichalik/db-sync-tool' },
        ]
      }
    ],

    sidebar: [
      {
        text: 'Usage',
        link: '/usage',
        items: [
          { text: 'TYPO3', link: '/usage/typo3' },
          { text: 'Symfony', link: '/usage/symfony' },
          { text: 'Drupal', link: '/usage/drupal' },
          { text: 'WordPress', link: '/usage/wordpress' },
          { text: 'Laravel', link: '/usage/laravel' }
        ]
      },
      {
        text: 'Configuration',
        link: '/configuration',
        items: [
          { text: 'Configuration discovery', link: '/configuration/discovery' },
          { text: 'Configuration reference', link: '/configuration/config-file' },
          { text: 'Authentication', link: '/configuration/authentication' },
          { text: 'Options', link: '/configuration/options' },
          { text: 'File synchronization', link: '/configuration/file-sync' },
          { text: 'PostgreSQL', link: '/configuration/postgresql' },
          { text: 'Data anonymization', link: '/configuration/anonymization' }
        ]
      },
      {
        text: 'Reference',
        link: '/reference',
        items: [
          { text: 'Console commands', link: '/reference/commands' },
          { text: 'CLI options', link: '/reference/cli' },
          { text: 'Sync modes', link: '/reference/sync-modes' }
        ]
      },
      { text: 'Migration', link: '/migration' },
      { text: 'Background', link: '/background' }
    ],

    socialLinks: [
      { icon: 'github', link: 'https://github.com/konradmichalik/php-sync-tool' }
    ],

    footer: {
      message: 'Released under the GPL-3.0-or-later License.',
      copyright: 'Copyright © 2026-present Konrad Michalik'
    },

    search: {
      provider: 'local'
    },

    editLink: {
      pattern: 'https://github.com/konradmichalik/php-sync-tool/edit/main/docs/:path',
      text: 'Edit this page on GitHub'
    }
  }
})
