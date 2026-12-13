import { defineConfig } from 'vitepress'

export default defineConfig({
  title: 'php-sync-tool',
  description: 'Synchronize MySQL/MariaDB databases and files between systems over SSH/rsync/SFTP with framework credential auto-detection',

  base: '/php-sync-tool/',

  srcExclude: ['development/**'],

  rewrites: {
    'README.md': 'index.md',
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
      { text: 'Guide', link: '/usage' },
      { text: 'Configuration', link: '/configuration' },
      { text: 'Reference', link: '/reference/sync-modes' },
      {
        text: 'Links',
        items: [
          { text: 'Packagist', link: 'https://packagist.org/packages/konradmichalik/php-sync-tool' },
          { text: 'db-sync-tool (predecessor)', link: 'https://github.com/konradmichalik/db-sync-tool' },
        ]
      }
    ],

    sidebar: {
      '/usage/': [
        {
          text: 'Getting Started',
          items: [
            { text: 'Introduction', link: '/background' },
            { text: 'Quick Start', link: '/usage' },
            { text: 'Coming from db-sync-tool', link: '/migration' }
          ]
        },
        {
          text: 'Framework Guides',
          items: [
            { text: 'TYPO3', link: '/usage/typo3' },
            { text: 'Symfony', link: '/usage/symfony' },
            { text: 'WordPress', link: '/usage/wordpress' },
            { text: 'Drupal', link: '/usage/drupal' },
            { text: 'Laravel', link: '/usage/laravel' }
          ]
        }
      ],
      '/configuration/': [
        {
          text: 'Configuration',
          items: [
            { text: 'Overview', link: '/configuration' },
            { text: 'Config File Reference', link: '/configuration/config-file' },
            { text: 'Authentication', link: '/configuration/authentication' },
            { text: 'Advanced Options', link: '/configuration/options' },
            { text: 'File Synchronization', link: '/configuration/file-sync' },
            { text: 'PostgreSQL', link: '/configuration/postgresql' },
            { text: 'Data Anonymization', link: '/configuration/anonymization' }
          ]
        }
      ],
      '/reference/': [
        {
          text: 'Reference',
          items: [
            { text: 'Sync Modes', link: '/reference/sync-modes' },
            { text: 'CLI Reference', link: '/reference/cli' }
          ]
        }
      ],
      '/development/': [
        {
          text: 'Development',
          items: [
            { text: 'Testing', link: '/development/testing' }
          ]
        }
      ]
    },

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
