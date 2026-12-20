#!/usr/bin/env python3
"""Convertit une histoire Twine 2 (format Harlowe 3) en jeu JSON jouable sur Minitel.

Usage : python3 convert.py <histoire.html> <sortie.json>

Relançable sans risque : lit le HTML sans le modifier et réécrit seulement le JSON de sortie.
Gère le sous-ensemble de Harlowe des petits jeux à choix :
  [[liens]], (set:), (if:)/(else-if:)/(else:), (link:)[...] avec (replace:)/(append:)/(prepend:),
  (button:), (link-goto:), (click: ?x)[(reload:)] pour « Rejouer », (history:) contains "...".
Le reste (script, musique, barre latérale, mise en forme HTML) est ignoré et signalé.
"""
import html
import json
import re
import sys
import unicodedata

WARNINGS = []

# ---------------------------------------------------------------- texte Minitel

# Caractères que MiniPaviCli::toG2 sait afficher ; le reste est translittéré.
MINITEL_OK = set("éèàçêÉÈÀÇÊßœŒüûúùöôóòïîíìëäâá£°±¼½¾ÂÎ")
REMPLACE = {"«": '"', "»": '"', "“": '"', "”": '"', "‘": "'", "’": "'", "…": "...",
            "–": "-", "—": "-", "\u00a0": " ", "\u202f": " "}


def minitel_text(s):
    out = []
    for c in s:
        if c in REMPLACE:
            out.append(REMPLACE[c])
        elif ord(c) < 128 or c in MINITEL_OK:
            out.append(c)
        else:
            out.append(unicodedata.normalize("NFKD", c).encode("ascii", "ignore").decode())
    return "".join(out)


def clean_markup(s):
    """Retire la mise en forme Harlowe et HTML, garde le texte."""
    s = re.sub(r"<script.*?</script>", "", s, flags=re.S | re.I)
    s = re.sub(r"<style.*?</style>", "", s, flags=re.S | re.I)
    s = re.sub(r"<br\s*/?>", "\n", s, flags=re.I)
    s = re.sub(r"<[^>]+>", "", s)
    s = re.sub(r"^\s*(=+><=+|=+>|<=+|=><=)\s*$", "", s, flags=re.M)  # alignements
    s = re.sub(r"^#+\s*", "", s, flags=re.M)                           # titres
    s = re.sub(r"\*\*|//|''|~~|\^\^|\*", "", s)                         # gras, italique...
    return minitel_text(s)


# ---------------------------------------------------------------- conditions

def parse_value(tok):
    tok = tok.strip()
    if tok in ("true", "false"):
        return ["lit", tok == "true"]
    if re.fullmatch(r"-?\d+(\.\d+)?", tok):
        return ["lit", float(tok) if "." in tok else int(tok)]
    m = re.fullmatch(r'"([^"]*)"|\'([^\']*)\'', tok)
    if m:
        return ["lit", m.group(1) if m.group(1) is not None else m.group(2)]
    m = re.fullmatch(r"\$(\w+)(?:'s\s+(\w+))?", tok)
    if m:
        return ["var", m.group(1) + ("." + m.group(2) if m.group(2) else "")]
    WARNINGS.append(f"valeur non comprise : {tok!r}")
    return ["lit", None]


def parse_cond(expr):
    expr = expr.strip()
    for op, word in (("or", " or "), ("and", " and ")):
        parts = re.split(rf"\s{op}\s", expr)
        if len(parts) > 1:
            return [op] + [parse_cond(p) for p in parts]
    if expr.startswith("not "):
        return ["not", parse_cond(expr[4:])]
    m = re.fullmatch(r'\(history:\s*\)\s*contains\s*"([^"]*)"', expr)
    if m:
        return ["visited", m.group(1)]
    m = re.fullmatch(r"(.+?)\s+is\s+not\s+(.+)", expr)
    if m:
        return ["ne", parse_value(m.group(1)), parse_value(m.group(2))]
    m = re.fullmatch(r"(.+?)\s+is\s+(.+)", expr)
    if m:
        return ["eq", parse_value(m.group(1)), parse_value(m.group(2))]
    return ["truthy", parse_value(expr)]


def split_args(s):
    """Découpe sur les virgules de premier niveau (hors chaînes et parenthèses)."""
    parts, depth, cur, quote = [], 0, "", None
    for k, c in enumerate(s):
        if quote:
            cur += c
            if c == quote:
                quote = None
        elif c in "\"'" and not (c == "'" and k and s[k - 1].isalnum()):  # pas l'apostrophe de $a's
            quote = c
            cur += c
        elif c == "(":
            depth += 1
            cur += c
        elif c == ")":
            depth -= 1
            cur += c
        elif c == "," and depth == 0:
            parts.append(cur)
            cur = ""
        else:
            cur += c
    if cur.strip():
        parts.append(cur)
    return [p.strip() for p in parts]


def parse_set(args):
    """(set: $a to X, $b's c to Y) -> {"a": X, "b.c": Y} ; une datamap est aplatie en "a.clé"."""
    out = {}
    for assign in split_args(args):
        m = re.fullmatch(r"\$(\w+)(?:'s\s+(\w+))?\s+to\s+(.+)", assign, re.S)
        if not m:
            WARNINGS.append(f"(set:) non compris : {assign!r}")
            continue
        name = m.group(1) + ("." + m.group(2) if m.group(2) else "")
        value = m.group(3).strip()
        dm = re.match(r"\((datamap|dm):(.*)\)\s*$", value, re.S)
        if dm:
            items = split_args(dm.group(2))
            for k, v in zip(items[0::2], items[1::2]):
                out[name + "." + parse_value(k)[1]] = parse_value(v)[1]
        else:
            v = parse_value(value)
            if v[0] == "lit":
                out[name] = v[1]
            else:
                WARNINGS.append(f"(set:) copie de variable ignorée : {assign!r}")
    return out


# ---------------------------------------------------------------- analyse d'un passage

def match_close(s, i, open_c, close_c):
    """Indice du caractère fermant correspondant à s[i] == open_c (gère les chaînes)."""
    depth, quote = 0, None
    for j in range(i, len(s)):
        c = s[j]
        if quote:
            if c == quote:
                quote = None
            continue
        if c == '"' and open_c == "(":
            quote = c
        elif c == open_c:
            depth += 1
        elif c == close_c:
            depth -= 1
            if depth == 0:
                return j
    raise ValueError(f"{open_c} non fermé près de : {s[i:i + 60]!r}")


HOOK_MACROS = {"if", "else-if", "elseif", "else", "link", "link-reveal", "button", "click",
               "replace", "append", "prepend", "link-goto", "link-reveal-goto", "unless"}


def is_bare_link(s, k):
    """(button:)[[Jouer]] : un lien seul derrière la macro, pas un crochet contenant un lien."""
    if not s.startswith("[[", k) or s.startswith("[[[", k):
        return False
    e = match_close(s, k, "[", "]")
    return s[e - 1] == "]" and not re.search(r"[\[\]]", s[k + 2:e - 1])


class Parser:
    def __init__(self, src, restart_hooks):
        self.src = src
        self.restart = restart_hooks
        self.counter = 0

    def next_action_id(self):
        self.counter += 1
        return f"a{self.counter}"

    def parse(self, s, in_link=False):
        nodes, i, text = [], 0, ""

        def flush():
            nonlocal text
            if text:
                for k, part in enumerate(re.split(r"<hr\s*/?>", text, flags=re.I)):
                    if k:
                        nodes.append({"t": "hr"})
                    if part:
                        nodes.append({"t": "text", "v": part})
            text = ""

        while i < len(s):
            if s.startswith("<script", i):
                i = s.lower().index("</script>", i) + len("</script>")
                continue
            if s.startswith("[[", i):
                j = s.index("]]", i)
                flush()
                nodes.append(self.link(s[i + 2:j]))
                i = j + 2
                continue
            m = re.match(r"\(([\w-]+):", s[i:])
            if m:
                name = m.group(1).lower()
                j = match_close(s, i, "(", ")")
                args = s[i + len(m.group(0)):j]
                i = j + 1
                hook = None
                k = i
                while k < len(s) and s[k] in " \t\n":
                    k += 1
                if name in HOOK_MACROS and k < len(s) and s[k] == "[" and not is_bare_link(s, k):
                    e = match_close(s, k, "[", "]")
                    hook = s[k + 1:e]
                    i = e + 1
                    i = self.skip_hook_name(s, i)
                flush()
                self.macro(name, args, hook, nodes, in_link)
                continue
            if s[i] == "[":
                e = match_close(s, i, "[", "]")
                body = s[i + 1:e]
                i = e + 1
                hname = None
                mh = re.match(r"<(\w+)\|", s[i:])
                if mh:
                    hname = mh.group(1)
                    i += len(mh.group(0))
                flush()
                if hname in self.restart:
                    nodes.append({"t": "restart", "label": clean_markup(body).strip() or "Rejouer"})
                else:
                    inner = self.parse(body, in_link)
                    # Décoration masquée par un lien (ex. le « / » entre deux choix) : ignorée.
                    if not any(n["t"] not in ("text", "hr") for n in walk(inner)) \
                            and clean_markup("".join(n.get("v", "") for n in inner)).strip(" /|-\n") == "":
                        continue
                    nodes.extend(inner)
                continue
            text += s[i]
            i += 1
        flush()
        return nodes

    @staticmethod
    def skip_hook_name(s, i):
        mh = re.match(r"<\w+\|", s[i:])
        return i + len(mh.group(0)) if mh else i

    def link(self, inner):
        if "->" in inner:
            label, target = inner.rsplit("->", 1)
        elif "<-" in inner:
            target, label = inner.split("<-", 1)
        elif "|" in inner:
            label, target = inner.split("|", 1)
        else:
            label = target = inner
        return {"t": "goto", "label": clean_markup(label).strip(), "to": target.strip()}

    def macro(self, name, args, hook, nodes, in_link):
        if name == "set":
            nodes.append({"t": "set", "vars": parse_set(args)})
        elif name in ("if", "unless"):
            cond = parse_cond(args)
            if name == "unless":
                cond = ["not", cond]
            nodes.append({"t": "if", "cond": cond, "then": self.parse(hook or ""), "else": []})
        elif name in ("else-if", "elseif", "else"):
            prev = last_if(nodes)
            if prev is None:
                WARNINGS.append(f"({name}:) sans (if:) avant")
                return
            body = self.parse(hook or "")
            if name == "else":
                prev["else"] = body
            else:
                prev["else"] = [{"t": "if", "cond": parse_cond(args), "then": body, "else": []}]
        elif name in ("link", "link-reveal"):
            label = parse_value(split_args(args)[0])[1]
            nodes.append({"t": "action", "id": self.next_action_id(), "label": clean_markup(str(label)).strip(),
                          "body": self.parse(hook or "", in_link=True)})
        elif name in ("link-goto", "link-reveal-goto"):
            a = [parse_value(x)[1] for x in split_args(args)]
            nodes.append({"t": "goto", "label": clean_markup(str(a[0])).strip(), "to": str(a[-1])})
        elif name == "button":
            nodes.extend(self.parse(hook or "", in_link))
        elif name in ("replace", "append", "prepend"):
            # Dans un lien : le texte révélé s'affiche à la place du lien. Ailleurs (barre latérale) : ignoré.
            if in_link and hook is not None:
                nodes.extend(self.parse(hook, in_link))
        elif name == "reload":
            nodes.append({"t": "restart", "label": "Rejouer"})
        elif name == "click":
            pass  # (click: ?x)[(reload:)] est traité via restart_hooks
        elif name in ("icon-restart", "icon-fullscreen", "icon-undo", "icon-redo"):
            pass
        else:
            WARNINGS.append(f"macro ignorée : ({name}:{args})")


def walk(nodes):
    for n in nodes:
        yield n
        for key in ("then", "else", "body"):
            yield from walk(n.get(key, []))


def last_if(nodes):
    for n in reversed(nodes):
        if n["t"] == "if":
            # descend dans les else-if déjà chaînés
            while n["else"] and len(n["else"]) == 1 and n["else"][0]["t"] == "if":
                n = n["else"][0]
            return n
        if n["t"] == "text" and n["v"].strip() == "":
            continue
        return None
    return None


def finish(nodes):
    """Nettoie le texte, retire les nœuds vides, marque les liens pris dans une phrase."""
    out = []
    for idx, n in enumerate(nodes):
        if n["t"] == "set" and not n["vars"]:
            continue
        if n["t"] == "text":
            v = clean_markup(n["v"])
            if v.strip() == "" and "\n" not in v:
                v = " " if v else ""
            if v:
                out.append({"t": "text", "v": v})
            continue
        for key in ("then", "else", "body"):
            if key in n:
                n[key] = finish(n[key])
        out.append(n)
    # Un lien est « dans le texte » s'il a du texte sur la même ligne, avant ou après.
    for idx, n in enumerate(out):
        if n["t"] in ("goto", "restart"):
            before = out[idx - 1]["v"] if idx > 0 and out[idx - 1]["t"] == "text" else "\n"
            after = out[idx + 1]["v"] if idx + 1 < len(out) and out[idx + 1]["t"] == "text" else "\n"
            if before.split("\n")[-1].strip() or after.split("\n")[0].strip(" .,;:!?"):
                n["inline"] = True
    return out


# ---------------------------------------------------------------- histoire complète

def convert(path):
    src = open(path, encoding="utf-8").read()
    story = re.search(r"<tw-storydata([^>]*)>", src)
    if not story:
        sys.exit("Pas de <tw-storydata> : ce n'est pas un fichier Twine 2 publié.")
    attrs = dict(re.findall(r'(\w[\w-]*)="([^"]*)"', story.group(1)))
    if attrs.get("format", "").lower() != "harlowe":
        WARNINGS.append(f"format {attrs.get('format')} : seul Harlowe est prévu, conversion approximative")
    passages, by_pid = {}, {}
    for m in re.finditer(r"<tw-passagedata([^>]*)>(.*?)</tw-passagedata>", src, re.S):
        pa = dict(re.findall(r'(\w[\w-]*)="([^"]*)"', m.group(1)))
        name = html.unescape(pa["name"])
        body = html.unescape(m.group(2))
        by_pid[pa["pid"]] = name
        restart = set(re.findall(r"\(click:\s*\?(\w+)\s*\)\s*\[\s*\(reload:\s*\)\s*\]", body))
        WARNINGS_before = len(WARNINGS)
        nodes = finish(Parser(body, restart).parse(body))
        for w in range(WARNINGS_before, len(WARNINGS)):
            WARNINGS[w] = f"[{name}] {WARNINGS[w]}"
        passages[name] = {"tags": pa.get("tags", "").split(), "body": nodes}
    for name, p in passages.items():
        for n in walk(p["body"]):
            if n["t"] == "goto" and n["to"] not in passages:
                WARNINGS.append(f"[{name}] lien vers un passage absent : {n['to']!r}")
    return {
        "format": "game-to-videotex/1",
        "title": minitel_text(html.unescape(attrs.get("name", "Jeu"))),
        "start": by_pid.get(attrs.get("startnode", "1")),
        "source": {"twine": attrs.get("creator-version"), "format": attrs.get("format"),
                   "format_version": attrs.get("format-version"), "ifid": attrs.get("ifid")},
        "passages": passages,
    }


def main():
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    game = convert(sys.argv[1])
    with open(sys.argv[2], "w", encoding="utf-8") as f:
        json.dump(game, f, ensure_ascii=False, indent=1)
        f.write("\n")
    print(f"{len(game['passages'])} passages -> {sys.argv[2]} (départ : {game['start']})")
    for w in dict.fromkeys(WARNINGS):
        print("  attention :", w)


if __name__ == "__main__":
    main()
