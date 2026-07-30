import type { Config } from 'tailwindcss'

const config: Config = {
  content: [
    './pages/**/*.{js,ts,jsx,tsx,mdx}',
    './components/**/*.{js,ts,jsx,tsx,mdx}',
    './app/**/*.{js,ts,jsx,tsx,mdx}',
  ],
  theme: {
    extend: {
      colors: {
        ink:      '#12212B',
        ink2:     '#1B323F',
        paper:    '#F2F4EF',
        paper2:   '#E4E8DF',
        emerald:  '#1F7A5C',
        brick:    '#B14634',
        gold:     '#C9A227',
        goldDark: '#A8871E',
        muted:    '#5B6B70',
      },
      fontFamily: {
        display: ['var(--font-space-grotesk)', 'sans-serif'],
        body:    ['var(--font-ibm-plex-sans)', 'sans-serif'],
        mono:    ['var(--font-ibm-plex-mono)', 'monospace'],
      },
    },
  },
  plugins: [],
}

export default config
