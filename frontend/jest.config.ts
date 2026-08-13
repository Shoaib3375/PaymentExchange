import type { Config } from 'jest'

const config: Config = {
  projects: [
    {
      displayName: 'default',
      testEnvironment: 'jsdom',
      setupFilesAfterEnv: ['<rootDir>/jest.setup.ts'],
      transform: { '^.+\\.(ts|tsx)$': ['ts-jest', { tsconfig: { jsx: 'react-jsx' } }] },
      moduleNameMapper: { '^@/(.*)$': '<rootDir>/$1' },
      testMatch: ['**/__tests__/**/*.test.(ts|tsx)'],
      testPathIgnorePatterns: ['middleware.test.ts'],
    },
    {
      displayName: 'middleware',
      testEnvironment: 'node',
      setupFiles: ['<rootDir>/__tests__/middleware.setup.ts'],
      transform: { '^.+\\.(ts|tsx)$': ['ts-jest', { tsconfig: { jsx: 'react-jsx' } }] },
      moduleNameMapper: { '^@/(.*)$': '<rootDir>/$1' },
      testMatch: ['**/__tests__/middleware.test.ts'],
    },
  ],
}

export default config
