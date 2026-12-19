function is_ident_char(ch) {
    return ch ~ /[A-Za-z0-9_$]/
}
function skip_ident(s, p, n,    c, q, start) {
    c = substr(s, p, 1)
    if (c == "`" || c == "'" || c == "\"") {
        q = c
        p++
        while (p <= n) {
            c = substr(s, p, 1)
            if (c == "\\" && q != "`" && p < n) {
                p += 2
                continue
            }
            if (c == q) {
                if (substr(s, p + 1, 1) == q) {
                    p += 2
                    continue
                }
                return p + 1
            }
            p++
        }
        return 0
    }
    start = p
    while (p <= n) {
        c = substr(s, p, 1)
        if (c ~ /[ \t\r\n@*\/;,()=]/) {
            break
        }
        p++
    }
    return (p > start) ? p : 0
}
function parse_definer(s, p, n,    endp) {
    # p points at the D of DEFINER; allow optional spaces around '='.
    p += 7
    while (p <= n && substr(s, p, 1) ~ /[ \t]/) p++
    if (substr(s, p, 1) != "=") return 0
    p++
    while (p <= n && substr(s, p, 1) ~ /[ \t]/) p++
    endp = skip_ident(s, p, n)
    if (!endp) return 0
    p = endp
    while (p <= n && substr(s, p, 1) ~ /[ \t]/) p++
    if (substr(s, p, 1) != "@") return 0
    p++
    while (p <= n && substr(s, p, 1) ~ /[ \t]/) p++
    endp = skip_ident(s, p, n)
    if (!endp) return 0
    return endp
}
BEGIN {
    in_sq = 0; in_dq = 0; in_bt = 0; in_block = 0
}
{
    line = $0
    n = length(line)
    if (!in_sq && !in_dq && !in_bt && !in_block && line ~ /^[ \t]*(--|#)/) {
        print line
        next
    }
    out = ""
    i = 1
    while (i <= n) {
        c = substr(line, i, 1)
        if (in_sq) {
            out = out c
            if (c == "\\" && i < n) {
                out = out substr(line, i + 1, 1)
                i += 2
                continue
            }
            if (c == "'") {
                if (substr(line, i + 1, 1) == "'") {
                    out = out "'"
                    i += 2
                    continue
                }
                in_sq = 0
            }
            i++
            continue
        }
        if (in_dq) {
            out = out c
            if (c == "\\" && i < n) {
                out = out substr(line, i + 1, 1)
                i += 2
                continue
            }
            if (c == "\"") {
                in_dq = 0
            }
            i++
            continue
        }
        if (in_bt) {
            out = out c
            if (c == "`") {
                if (substr(line, i + 1, 1) == "`") {
                    out = out "`"
                    i += 2
                    continue
                }
                in_bt = 0
            }
            i++
            continue
        }
        if (in_block) {
            if (c == "*" && substr(line, i + 1, 1) == "/") {
                out = out "*/"
                i += 2
                in_block = 0
                continue
            }
            out = out c
            i++
            continue
        }
        if (c == "/" && substr(line, i + 1, 1) == "*") {
            if (substr(line, i + 2, 1) == "!") {
                # Executable versioned comment: keep scanning its content.
                out = out "/*"
                i += 2
                continue
            }
            out = out "/*"
            i += 2
            in_block = 1
            continue
        }
        if (c == "'") {
            in_sq = 1
            out = out c
            i++
            continue
        }
        if (c == "\"") {
            in_dq = 1
            out = out c
            i++
            continue
        }
        if (c == "`") {
            in_bt = 1
            out = out c
            i++
            continue
        }
        if ((c == "D" || c == "d") &&
            (i == 1 || !is_ident_char(substr(line, i - 1, 1))) &&
            tolower(substr(line, i, 7)) == "definer") {
            endp = parse_definer(line, i, n)
            if (endp > 0) {
                nc = (endp <= n) ? substr(line, endp, 1) : ""
                if (nc == "" || nc ~ /[ \t\r\n*]/) {
                    i = endp
                    continue
                }
            }
        }
        out = out c
        i++
    }
    print out
}
