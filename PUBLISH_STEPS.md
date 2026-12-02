# Publication Packagist — `veilio/sdk`

Repo : https://github.com/VeilioAPI/veilio-sdk-php

## Première publication

1. Compte [Packagist](https://packagist.org/) + lien GitHub
2. **Submit package** → URL `https://github.com/VeilioAPI/veilio-sdk-php`
3. Activer le webhook GitHub (proposé par Packagist)
4. Taguer une release :

```bash
git tag v1.0.0
git push origin v1.0.0
# ou : gh release create v1.0.0 --title "v1.0.0" --generate-notes
```

5. Vérifier : https://packagist.org/packages/veilio/sdk  
6. Installer : `composer require veilio/sdk`

## Versions suivantes

```bash
# commits sur main
git tag v1.1.0
git push origin v1.1.0
```

Le webhook Packagist synchronise le nouveau tag.

## Checklist

- [ ] `composer.json` name = `veilio/sdk`
- [ ] Smoke test tokenize → detokenize → shred avec une vraie clé
- [ ] Tag `v1.0.0` poussé
- [ ] Package visible sur Packagist
