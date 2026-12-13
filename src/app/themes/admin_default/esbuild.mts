import { fileURLToPath } from 'url';
import { dirname, join, resolve } from 'path';
import {
  buildCssFile,
  buildJsFile,
  getThemeBuildPaths,
  prepareThemeBuildDirs,
  sharedLoaders,
  writeAssetManifest,
} from '../../../../frontend/tools/esbuild-helpers.mts';
import { buildIconSprite } from '../../../../frontend/tools/icon-sprite.mts';

const __dirname = dirname(fileURLToPath(import.meta.url));
const isProduction = process.env.NODE_ENV === 'production';
const rootDir = resolve(__dirname, '../../../..');
const nodeModulesDir = resolve(rootDir, 'node_modules');
const adminLoaders = { ...sharedLoaders, '.svg': 'dataurl' } as const;

async function build() {
  console.log(`Building admin_default theme (${isProduction ? 'production' : 'development'}) with esbuild ...`);

  const startTime = Date.now();

  try {
    // Clientlix: the sources are in assets-src/, the build is served from public/themes/admin_default/assets/build.
    const paths = getThemeBuildPaths(resolve(rootDir, 'src/public/themes/admin_default'));
    await prepareThemeBuildDirs(paths);

    console.log('Generating icon sprite...');
    await buildIconSprite({
      manifestPath: resolve(__dirname, 'icon-manifest.json'),
      outputDir: paths.symbolDir,
      sources: [
        { name: 'custom', dir: resolve(__dirname, 'custom-icons'), variant: 'custom' },
        // Clientlix core patch: Bootstrap Icons replace Tabler icons (ids kept through the manifest map).
        { name: 'bootstrap-icons', dir: resolve(nodeModulesDir, 'bootstrap-icons/icons'), variant: 'bootstrap' },
      ],
    });

    await buildCssFile({
      entryPoint: resolve(__dirname, 'assets-src/scss/clientlix.scss'),
      outfile: join(paths.cssDir, 'clientlix.css'),
      nodeModulesDir,
      isProduction,
      loader: adminLoaders,
      themePath: __dirname,
      purge: {
        area: 'admin',
        // Clientlix core patch: CKEditor adds its classes at run time, so the editor height rule was purged.
        additionalStandardSafelist: [/^flag-country-/, /^clr-/, /^ck(-|$)/],
      },
    });

    // Clientlix (Phase 9, #62): the design system shared with the client area, loaded after clientlix-admin.css.
    await buildCssFile({
      entryPoint: resolve(rootDir, 'frontend/styles/design-system/clientlix-ds.scss'),
      outfile: join(paths.cssDir, 'clientlix-ds.css'),
      nodeModulesDir,
      isProduction,
      loader: adminLoaders,
      themePath: __dirname,
    });

    for (const name of ['vendor', 'vendor.rtl']) {
      await buildCssFile({
        entryPoint: resolve(__dirname, `assets-src/css/${name}.css`),
        outfile: join(paths.cssDir, `${name}.css`),
        nodeModulesDir,
        isProduction,
        loader: adminLoaders,
        themePath: __dirname,
        purge: {
          area: 'admin',
          additionalStandardSafelist: [/^flag-country-/, /^clr-/],
        },
      });
    }

    await buildJsFile({
      entryPoint: resolve(__dirname, 'assets-src/clientlix.ts'),
      outdir: paths.jsDir,
      entryNames: '[name]',
      chunkNames: 'chunks/[name]-[hash]',
      isProduction,
      loader: adminLoaders,
      splitting: true,
    });

    await writeAssetManifest(paths.buildDir, {
      'build/clientlix.js': '/themes/admin_default/assets/build/js/clientlix.js',
      'build/vendor.css': '/themes/admin_default/assets/build/css/vendor.css',
      'build/vendor.rtl.css': '/themes/admin_default/assets/build/css/vendor.rtl.css',
      'build/clientlix.css': '/themes/admin_default/assets/build/css/clientlix.css',
      'build/clientlix-ds.css': '/themes/admin_default/assets/build/css/clientlix-ds.css',
      'build/symbol/icons-sprite.svg': '/themes/admin_default/assets/build/symbol/icons-sprite.svg',
    });

    const duration = ((Date.now() - startTime) / 1000).toFixed(2);
    console.log(`Build complete in ${duration}s\n`);

  } catch (error) {
    console.error('Build failed:', error);
    process.exit(1);
  }
}

build();
